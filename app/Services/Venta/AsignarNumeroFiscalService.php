<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Domain\Exceptions\CaiException;
use App\Models\Cai;
use App\Models\Tienda;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Toma el siguiente número fiscal del CAI activo de la tienda (§8.5).
 *
 * ── Mismo contrato que el correlativo interno ────────────────────────────
 * `SELECT … FOR UPDATE` sobre la fila del CAI, dentro de la transacción de la
 * venta. Dos cajas cobrando al mismo tiempo NO pueden llevarse el mismo
 * número: repetir un número ante el SAR es un problema serio, y una condición
 * de carrera de milisegundos alcanza para producirlo.
 *
 * ── Se niega ANTES de imprimir, no después ───────────────────────────────
 * Vencido o agotado, este servicio lanza y la venta entera se revierte. La
 * alternativa —emitir igual y avisar— deja en manos de la clienta un documento
 * que el SAR no reconoce.
 *
 * ── La fecha que manda es la de la caja (§7.5) ───────────────────────────
 * No el reloj. Una venta de la 1 am pertenece al día que abrió el turno, y es
 * contra ESE día que se mide la vigencia del CAI.
 */
final class AsignarNumeroFiscalService
{
    /**
     * `$uso`: 'factura' o 'nota_credito' (4-dic-2026). El SAR autoriza un
     * CAI por tipo de documento: la nota de crédito no sale del rango de las
     * facturas.
     *
     * @return array{cai: Cai, numero: string}
     */
    public function tomar(Tienda $tienda, ?Carbon $fechaOperacion = null, string $uso = 'factura'): array
    {
        /*
         * Mismo guardarraíl que SiguienteCorrelativoService: sin transacción,
         * el lock no existe y el número se puede entregar dos veces. Falla
         * ruidosamente en vez de generar un duplicado silencioso.
         */
        if (DB::transactionLevel() === 0) {
            throw CaiException::fueraDeTransaccion();
        }

        $cai = Cai::query()
            ->where('tienda_id', $tienda->id)
            ->where('uso', $uso)
            ->activos()
            ->lockForUpdate()
            ->first();

        if (! $cai instanceof Cai) {
            throw CaiException::noHayCaiActivo($tienda->nombre);
        }

        $fecha = $fechaOperacion ?? Carbon::today();

        if ($cai->estaVencido($fecha)) {
            throw CaiException::vencido($tienda->nombre, $cai->fecha_limite_emision->format('d/m/Y'));
        }

        if ($cai->estaAgotado()) {
            throw CaiException::agotado($tienda->nombre, $cai->rangoHastaFormateado());
        }

        $correlativo = $cai->proximo();

        $cai->update(['ultimo_emitido' => $correlativo]);

        return [
            'cai'    => $cai,
            'numero' => $cai->numeroFormateado($correlativo),
        ];
    }

    /**
     * El CAI vigente de la tienda, o null. Es lo que consultan el panel y los
     * avisos de "se está acabando" — nunca consume nada.
     */
    public function activoDe(Tienda $tienda, string $uso = 'factura'): ?Cai
    {
        return Cai::query()->where('tienda_id', $tienda->id)->where('uso', $uso)->activos()->first();
    }
}
