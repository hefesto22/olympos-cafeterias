<?php

declare(strict_types=1);

namespace App\Services\Caja;

use App\Domain\Exceptions\CajaException;
use App\Enums\EstadoCajaSesion;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\Devolucion;
use App\Models\PagoVenta;
use App\Models\User;
use App\Support\Dinero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cierra el turno con arqueo A CIEGAS (§8.4).
 *
 * ── Por qué a ciegas ─────────────────────────────────────────────────────
 * La cajera digita lo que CONTÓ antes de ver el total del sistema. Un cierre
 * que muestra el esperado primero no detecta faltantes: la persona ajusta lo
 * que escribe a lo que ve, y el arqueo se vuelve un trámite.
 *
 * Por eso el monto contado ENTRA como parámetro de este método. La diferencia
 * se calcula acá, del lado del servidor, y recién ahí se puede mostrar. No hay
 * forma de pedirle al sistema el esperado antes de haber contado.
 *
 * ── Los totales se recalculan, no se acumulan ────────────────────────────
 * Se suman los pagos de las ventas COBRADAS del turno en el momento del
 * cierre. Un contador que se va incrementando venta por venta se desincroniza
 * en cuanto una anulación no lo resta, y nadie lo nota hasta el arqueo.
 */
final class CerrarCajaService
{
    public function cerrar(
        CajaSesion $sesion,
        User $usuario,
        string $montoContado,
        ?string $notas = null,
    ): CajaSesion {
        if (! $sesion->estaAbierta()) {
            throw CajaException::yaEstaCerrada();
        }

        if (Dinero::esNegativo($montoContado)) {
            throw CajaException::montoNegativo();
        }

        return DB::transaction(function () use ($sesion, $usuario, $montoContado, $notas): CajaSesion {
            $sesion->refresh();

            if (! $sesion->estaAbierta()) {
                throw CajaException::yaEstaCerrada();
            }

            $totales = $this->totalesPorFormaDePago($sesion);

            // Lo que salió en efectivo por devoluciones (4-dic-2026).
            $devuelto = Dinero::redondear((string) Devolucion::query()->where('caja_sesion_id', $sesion->id)->sum('total'));

            $esperado = Dinero::restar(Dinero::sumar($sesion->monto_apertura, $totales[FormaPago::Efectivo->value]), $devuelto);
            $diferencia = Dinero::redondear(Dinero::restar($montoContado, $esperado));

            $sesion->update([
                'total_efectivo'      => $totales[FormaPago::Efectivo->value],
                'total_tarjeta'       => $totales[FormaPago::Tarjeta->value],
                'total_transferencia' => $totales[FormaPago::Transferencia->value],
                'total_otro'          => $totales[FormaPago::Otro->value],
                'total_devuelto'      => $devuelto,
                'monto_contado'       => $montoContado,
                // Negativo = faltante. Positivo = sobrante. Los dos importan:
                // un sobrante repetido suele ser un cobro que no se registró.
                'diferencia'   => $diferencia,
                'estado'       => EstadoCajaSesion::Cerrada,
                'cerrada_en'   => Carbon::now(),
                'cerrada_por'  => $usuario->id,
                'notas_cierre' => $notas,
            ]);

            return $sesion->refresh();
        });
    }

    /**
     * Suma los pagos de las ventas COBRADAS del turno, por forma de pago.
     *
     * Las anuladas quedan fuera: su dinero se devolvió y no está en la caja.
     *
     * @return array<string, string>
     */
    private function totalesPorFormaDePago(CajaSesion $sesion): array
    {
        $totales = array_fill_keys(FormaPago::valores(), '0.00');

        $filas = PagoVenta::query()
            ->join('ventas', 'ventas.id', '=', 'pagos_venta.venta_id')
            ->where('ventas.caja_sesion_id', $sesion->id)
            ->where('ventas.estado', EstadoVenta::Cobrada->value)
            ->groupBy('pagos_venta.forma_pago')
            ->selectRaw('pagos_venta.forma_pago, SUM(pagos_venta.monto) AS total')
            ->pluck('total', 'forma_pago');

        foreach ($filas as $forma => $total) {
            // El SUM() de Postgres vuelve como string justamente porque la
            // columna es NUMERIC: se normaliza sin pasar nunca por float.
            $totales[(string) $forma] = Dinero::redondear($total);
        }

        return $totales;
    }
}
