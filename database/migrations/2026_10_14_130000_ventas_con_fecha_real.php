<?php

declare(strict_types=1);

use App\Models\Venta;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Las ventas ya cobradas pasan a la fecha REAL de su cobro (14-oct-2026).
 *
 * ── Por qué ──────────────────────────────────────────────────────────────
 * Hasta hoy cada venta heredaba la fecha de apertura del turno. Un turno
 * abierto el 13 a las 20:35 y nunca cerrado dejó con fecha 13 lo que se
 * vendió el 14. Mauricio decidió (14-oct-2026) que cada venta lleve el día en
 * que se cobró; esta migración pone al día las que ya existen, con la misma
 * regla que hoy usa el cobro (App\Support\DiaDeCaja).
 *
 * ── Qué toca ─────────────────────────────────────────────────────────────
 *   · `ventas.fecha_operacion` ← el día de `cobrada_en` en hora de Honduras.
 *   · Sus movimientos de kardex: la salida, al día del cobro; la vuelta de
 *     una anulación, al día de `anulada_en`.
 *   · Cada venta que cambia deja su antes y después en la bitácora.
 *
 * NO toca el arqueo: los turnos se cuadran por `caja_sesion_id`, no por fecha.
 *
 * El kardex es append-only con un trigger. Se apaga SOLO dentro de esta
 * migración —que corre en una transacción: si algo falla, el trigger vuelve
 * encendido con todo lo demás— y se vuelve a encender al terminar.
 *
 * La zona horaria sale de `config('app.timezone')` y la conversión la hace
 * Postgres sobre la hora guardada; no se usa el reloj de la base (§7.5).
 */
return new class extends Migration
{
    private const MOTIVO = 'Fecha corregida al día real del cobro (14-oct-2026): antes la venta tomaba la fecha de apertura del turno.';

    public function up(): void
    {
        $this->corregirDatos();
    }

    public function down(): void
    {
        // Sin vuelta atrás: la fecha vieja era la del turno, y volver a ella
        // es volver al error. La bitácora guarda la fecha anterior de cada
        // venta por si hiciera falta mirarla.
    }

    public function corregirDatos(): void
    {
        $zona = (string) config('app.timezone');
        $ahora = Carbon::now();

        DB::statement('ALTER TABLE movimientos_inventario DISABLE TRIGGER movimientos_inventario_append_only');

        try {
            $ventas = DB::table('ventas')
                ->whereNotNull('cobrada_en')
                ->whereRaw('(cobrada_en AT TIME ZONE ?)::date <> fecha_operacion', [$zona])
                ->selectRaw('id, fecha_operacion, (cobrada_en AT TIME ZONE ?)::date AS fecha_real', [$zona])
                ->orderBy('id')
                ->get();

            foreach ($ventas as $venta) {
                $antes = Carbon::parse((string) $venta->fecha_operacion)->toDateString();
                $real = Carbon::parse((string) $venta->fecha_real)->toDateString();

                DB::table('ventas')->where('id', $venta->id)->update([
                    'fecha_operacion' => $real,
                    'updated_at'      => $ahora,
                ]);

                DB::table('movimientos_inventario')
                    ->where('referencia_type', Venta::class)
                    ->where('referencia_id', $venta->id)
                    ->where('tipo', 'venta')
                    ->update(['fecha_operacion' => $real]);

                DB::table('activity_log')->insert([
                    'log_name'          => 'default',
                    'description'       => self::MOTIVO,
                    'subject_type'      => Venta::class,
                    'subject_id'        => $venta->id,
                    'event'             => 'updated',
                    'attribute_changes' => json_encode([
                        'attributes' => ['fecha_operacion' => $real],
                        'old'        => ['fecha_operacion' => $antes],
                    ], JSON_THROW_ON_ERROR),
                    'properties' => json_encode(['motivo' => self::MOTIVO], JSON_THROW_ON_ERROR),
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }

            /*
             * La vuelta al inventario de una anulación también tomaba la
             * fecha del turno abierto. Va al día real de la anulación, aunque
             * la venta en sí ya tuviera bien su fecha.
             */
            DB::statement("
                UPDATE movimientos_inventario AS m
                SET fecha_operacion = (v.anulada_en AT TIME ZONE ?)::date
                FROM ventas AS v
                WHERE m.referencia_type = ?
                  AND m.referencia_id = v.id
                  AND m.tipo = 'anulacion_venta'
                  AND v.anulada_en IS NOT NULL
                  AND m.fecha_operacion <> (v.anulada_en AT TIME ZONE ?)::date
            ", [$zona, Venta::class, $zona]);
        } finally {
            DB::statement('ALTER TABLE movimientos_inventario ENABLE TRIGGER movimientos_inventario_append_only');
        }
    }
};
