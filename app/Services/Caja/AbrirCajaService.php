<?php

declare(strict_types=1);

namespace App\Services\Caja;

use App\Domain\Exceptions\CajaException;
use App\Enums\EstadoCajaSesion;
use App\Models\Caja;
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
 * ── Un turno abierto por caja y uno por persona (5-dic-2026) ────────────
 * La regla la hacen cumplir dos índices únicos parciales en la base. Acá se valida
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
    /**
     * Abre el turno de una persona en una caja (5-dic-2026: varias cajas).
     *
     * Sin caja, la primera activa de la tienda: así una tienda de una sola
     * caja no tiene que elegir nada.
     */
    public function abrir(
        Tienda $tienda,
        User $usuario,
        string $montoApertura = '0.00',
        ?Carbon $fechaOperacion = null,
        ?Caja $caja = null,
    ): CajaSesion {
        if (Dinero::esNegativo($montoApertura)) {
            throw CajaException::montoNegativo();
        }

        $caja ??= $tienda->cajas()->activas()->orderBy('id')->first();

        if (! $caja instanceof Caja || $caja->tienda_id !== $tienda->id || ! $caja->activa) {
            throw CajaException::sinCaja($tienda->nombre);
        }

        $ahora = Carbon::now();
        $fecha = $fechaOperacion ?? $ahora->copy()->startOfDay();

        return DB::transaction(function () use ($tienda, $usuario, $montoApertura, $ahora, $fecha, $caja): CajaSesion {
            // La fila de la caja hace de cerrojo: dos personas abriendo la
            // misma caja en el mismo segundo se forman una detrás de otra.
            Caja::query()->whereKey($caja->id)->lockForUpdate()->first();

            $suya = CajaSesion::query()->with('caja:id,nombre')
                ->where('usuario_id', $usuario->id)
                ->abiertas()
                ->first();

            if ($suya instanceof CajaSesion) {
                throw CajaException::yaTenesUnaAbierta($suya->caja->nombre);
            }

            $ocupada = CajaSesion::query()->with('usuario:id,name')
                ->where('caja_id', $caja->id)
                ->abiertas()
                ->first();

            if ($ocupada instanceof CajaSesion) {
                throw CajaException::cajaOcupada($caja->nombre, $ocupada->usuario->name);
            }

            try {
                return CajaSesion::create([
                    'tienda_id'       => $tienda->id,
                    'caja_id'         => $caja->id,
                    'usuario_id'      => $usuario->id,
                    'fecha_operacion' => $fecha->toDateString(),
                    'abierta_en'      => $ahora,
                    'monto_apertura'  => $montoApertura,
                    'estado'          => EstadoCajaSesion::Abierta,
                ]);
            } catch (QueryException $e) {
                // 23505 = unique_violation: los índices parciales haciendo su
                // trabajo cuando dos requests llegaron al mismo milisegundo.
                if ($e->getCode() === '23505') {
                    throw CajaException::yaHayUnaAbierta($caja->nombre);
                }

                throw $e;
            }
        });
    }

    /**
     * El turno abierto de esta persona en la tienda, o null. Es lo que
     * consulta la pantalla de venta: cada quien cobra en SU turno.
     */
    public function abiertaDe(Tienda $tienda, User $usuario): ?CajaSesion
    {
        return CajaSesion::query()
            ->where('tienda_id', $tienda->id)
            ->where('usuario_id', $usuario->id)
            ->abiertas()
            ->first();
    }
}
