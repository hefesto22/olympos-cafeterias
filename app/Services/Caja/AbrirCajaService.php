<?php

declare(strict_types=1);

namespace App\Services\Caja;

use App\Domain\Exceptions\CajaException;
use App\Enums\EstadoCajaSesion;
use App\Models\CajaSesion;
use App\Models\Tienda;
use App\Models\User;
use App\Support\Dinero;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Abre el turno de caja (§8.4).
 *
 * ── El fondo inicial es explícito ────────────────────────────────────────
 * Sin caja abierta no se cobra. Abrir con el fondo es parte del ritual del día
 * en un mostrador, no una fricción que haya que ahorrarle a nadie: sin ese
 * número, el arqueo del cierre no significa nada.
 *
 * ── Una sola caja abierta por tienda (§8.7 #8) ───────────────────────────
 * La regla la hace cumplir un índice único parcial en la base. Acá se valida
 * ANTES para dar un mensaje humano, pero la validación de PHP puede perder la
 * carrera contra otro request — por eso además se captura la violación del
 * índice y se traduce al mismo error. Cinturón y arnés.
 *
 * ── fecha_operacion del TURNO (§7.5) ─────────────────────────────────────
 * Es el día en que se abrió, y solo nombra al turno en Cortes de caja. Las
 * ventas ya NO la heredan (14-oct-2026): cada una lleva el día real de su
 * cobro (App\Support\DiaDeCaja). Y la hora la genera PHP, nunca Postgres: un
 * VPS en UTC correría el corte 6 horas.
 */
final class AbrirCajaService
{
    public function abrir(
        Tienda $tienda,
        User $usuario,
        string $montoApertura = '0.00',
        ?Carbon $fechaOperacion = null,
    ): CajaSesion {
        if (Dinero::esNegativo($montoApertura)) {
            throw CajaException::montoNegativo();
        }

        $ahora = Carbon::now();
        $fecha = $fechaOperacion ?? $ahora->copy()->startOfDay();

        return DB::transaction(function () use ($tienda, $usuario, $montoApertura, $ahora, $fecha): CajaSesion {
            $abierta = CajaSesion::query()
                ->where('tienda_id', $tienda->id)
                ->abiertas()
                ->lockForUpdate()
                ->exists();

            if ($abierta) {
                throw CajaException::yaHayUnaAbierta($tienda->nombre);
            }

            try {
                return CajaSesion::create([
                    'tienda_id'       => $tienda->id,
                    'usuario_id'      => $usuario->id,
                    'fecha_operacion' => $fecha->toDateString(),
                    'abierta_en'      => $ahora,
                    'monto_apertura'  => $montoApertura,
                    'estado'          => EstadoCajaSesion::Abierta,
                ]);
            } catch (QueryException $e) {
                // 23505 = unique_violation. Es el índice parcial haciendo su
                // trabajo cuando dos requests llegaron al mismo milisegundo.
                if ($e->getCode() === '23505') {
                    throw CajaException::yaHayUnaAbierta($tienda->nombre);
                }

                throw $e;
            }
        });
    }

    /**
     * La sesión abierta de la tienda, o null. Es lo que consulta la pantalla
     * de venta antes de dejar cobrar.
     */
    public function abiertaDe(Tienda $tienda): ?CajaSesion
    {
        return CajaSesion::query()
            ->where('tienda_id', $tienda->id)
            ->abiertas()
            ->first();
    }
}
