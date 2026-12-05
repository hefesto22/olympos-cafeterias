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
use App\Support\Permisos;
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

        // 5-dic-2026: la cierra quien la abrió o el administrador.
        if (! self::puedeCerrar($sesion, $usuario)) {
            throw CajaException::noEsTuTurno($sesion->usuario->name);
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
            $devuelto = $this->devueltoDe($sesion);

            $esperado = Dinero::restar(Dinero::sumar($sesion->monto_apertura, $totales[FormaPago::Efectivo->value]), $devuelto);
            $diferencia = Dinero::redondear(Dinero::restar($montoContado, $esperado));

            $sesion->update([
                'total_efectivo'      => $totales[FormaPago::Efectivo->value],
                'total_tarjeta'       => $totales[FormaPago::Tarjeta->value],
                'total_sin_contacto'  => $totales[FormaPago::SinContacto->value],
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
     * El cierre de las 11:59 p. m. (4-dic-2026): el turno que nadie cerró.
     *
     * Congela los totales igual que un cierre normal, pero SIN contado ni
     * diferencia: el sistema no puede contar billetes. Queda "pendiente de
     * revisión" hasta que alguien cuente a ciegas (revisar()). La hora del
     * cierre es la de la noche en que se olvidó, no la de la mañana en que la
     * PC volvió a prender.
     */
    public function cerrarAutomaticamente(CajaSesion $sesion, Carbon $cuando): CajaSesion
    {
        return DB::transaction(function () use ($sesion, $cuando): CajaSesion {
            /** @var CajaSesion $sesion */
            $sesion = CajaSesion::query()->lockForUpdate()->findOrFail($sesion->id);

            if (! $sesion->estaAbierta()) {
                return $sesion;
            }

            $totales = $this->totalesPorFormaDePago($sesion);

            $sesion->update([
                'total_efectivo'          => $totales[FormaPago::Efectivo->value],
                'total_tarjeta'           => $totales[FormaPago::Tarjeta->value],
                'total_sin_contacto'      => $totales[FormaPago::SinContacto->value],
                'total_transferencia'     => $totales[FormaPago::Transferencia->value],
                'total_otro'              => $totales[FormaPago::Otro->value],
                'total_devuelto'          => $this->devueltoDe($sesion),
                'monto_contado'           => null,
                'diferencia'              => null,
                'estado'                  => EstadoCajaSesion::PorRevisar,
                'cerrada_en'              => $cuando,
                'cerrada_por'             => null,
                'cerrada_automaticamente' => true,
                'notas_cierre'            => 'Cerrada sola a las '.$cuando->format('h:i a').' del '.$cuando->format('d/m/Y').': nadie la cerró. Falta contar el efectivo.',
            ]);

            return $sesion->refresh();
        });
    }

    /**
     * Contar a ciegas un turno que cerró el sistema (4-dic-2026). Los totales
     * ya quedaron congelados a las 11:59: acá solo entra lo contado y sale la
     * diferencia, igual que en un cierre normal.
     */
    public function revisar(CajaSesion $sesion, User $usuario, string $montoContado, ?string $notas = null): CajaSesion
    {
        if (! self::puedeCerrar($sesion, $usuario)) {
            throw CajaException::noEsTuTurno($sesion->usuario->name);
        }

        if (Dinero::esNegativo($montoContado)) {
            throw CajaException::montoNegativo();
        }

        return DB::transaction(function () use ($sesion, $usuario, $montoContado, $notas): CajaSesion {
            /** @var CajaSesion $sesion */
            $sesion = CajaSesion::query()->lockForUpdate()->findOrFail($sesion->id);

            if (! $sesion->estaPorRevisar()) {
                throw CajaException::noEstaPorRevisar();
            }

            $contado = Dinero::redondear($montoContado);
            $nota = trim((string) $notas);

            $sesion->update([
                'monto_contado' => $contado,
                'diferencia'    => Dinero::redondear(Dinero::restar($contado, $sesion->efectivoEsperado())),
                'estado'        => EstadoCajaSesion::Cerrada,
                'cerrada_por'   => $usuario->id,
                'notas_cierre'  => trim(($sesion->notas_cierre ?? '').' Contada por '.$usuario->name.' el '.Carbon::now()->format('d/m/Y h:i a').'.'.($nota === '' ? '' : ' '.$nota)),
            ]);

            return $sesion->refresh();
        });
    }

    /**
     * ¿Puede esta persona cerrar (o contar) este turno? (5-dic-2026)
     *
     * Quien lo abrió responde por su cajón; el administrador
     * (`Revisar:CajaSesion`) puede cerrar el de cualquiera.
     */
    public static function puedeCerrar(CajaSesion $sesion, User $usuario): bool
    {
        return $sesion->usuario_id === $usuario->id || $usuario->can(Permisos::revisarCaja());
    }

    /**
     * Cómo va el turno: con cuánto abrió, cuánto entró por cada forma y cuánto
     * DEBE haber en el cajón (5-dic-2026: se muestra antes de contar, por
     * decisión de Mauricio; la diferencia se guarda igual).
     *
     * @return array{fondo: string, efectivo: string, tarjeta: string, sin_contacto: string, transferencia: string, devuelto: string, esperado: string}
     */
    public function resumen(CajaSesion $sesion): array
    {
        $totales = $this->totalesPorFormaDePago($sesion);
        $devuelto = $this->devueltoDe($sesion);

        return [
            'fondo'         => Dinero::redondear($sesion->monto_apertura),
            'efectivo'      => $totales[FormaPago::Efectivo->value],
            'tarjeta'       => $totales[FormaPago::Tarjeta->value],
            'sin_contacto'  => $totales[FormaPago::SinContacto->value],
            'transferencia' => $totales[FormaPago::Transferencia->value],
            'devuelto'      => $devuelto,
            'esperado'      => Dinero::redondear(Dinero::restar(Dinero::sumar($sesion->monto_apertura, $totales[FormaPago::Efectivo->value]), $devuelto)),
        ];
    }

    /**
     * Lo que salió en efectivo por devoluciones (4-dic-2026).
     */
    private function devueltoDe(CajaSesion $sesion): string
    {
        return Dinero::redondear((string) Devolucion::query()->where('caja_sesion_id', $sesion->id)->sum('total'));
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
