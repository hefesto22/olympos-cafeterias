<?php

declare(strict_types=1);

use App\Models\CajaSesion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * El vuelto deja de contarse como efectivo en la caja (14-oct-2026).
 *
 * ── El error ─────────────────────────────────────────────────────────────
 * Venta de L 54.00 pagada con L 60.00: el pago se guardaba como 60.00 y el
 * arqueo esperaba fondo + 60. Cada vuelto que se dio aparecía al cierre como
 * un faltante que nadie robó.
 *
 * ── La corrección (aprobada por Mauricio, 14-oct-2026) ───────────────────
 *   1. `pagos_venta.recibido`: lo que la clienta entregó, solo en efectivo.
 *      `monto` pasa a ser lo que QUEDÓ: la suma de los pagos es el total.
 *   2. Los pagos ya guardados se corrigen igual que lo hace hoy el cobro
 *      (App\Domain\Venta\PagosNetos): el vuelto sale del último efectivo hacia
 *      atrás; un efectivo devuelto entero no deja fila.
 *   3. Los turnos CERRADOS se recalculan: total por forma de pago, y la
 *      diferencia contra lo que se contó esa noche. Lo contado NO se toca: es
 *      el respaldo del arqueo. Cada turno que cambia deja su antes y después
 *      en la bitácora.
 *
 * La corrección de datos vive en `corregirDatos()`, pública, para que el test
 * la corra sobre datos con la forma vieja. Todo dentro de la transacción de la
 * migración: si un pago no cuadra, no se corrige nada.
 */
return new class extends Migration
{
    private const MOTIVO = 'Esperado recalculado (14-oct-2026): el vuelto se contaba como efectivo que quedaba en la caja. Lo contado no cambió.';

    public function up(): void
    {
        Schema::table('pagos_venta', function (Blueprint $table): void {
            $table->decimal('recibido', 14, 2)->nullable()
                ->comment('Lo que entregó la clienta, solo en efectivo. monto = lo que quedó en la caja; la diferencia es el vuelto');
        });

        $this->corregirDatos();

        DB::statement("
            ALTER TABLE pagos_venta
            ADD CONSTRAINT pagos_venta_recibido_valido
            CHECK (recibido IS NULL OR (forma_pago = 'efectivo' AND recibido >= monto))
        ");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE pagos_venta DROP CONSTRAINT IF EXISTS pagos_venta_recibido_valido');

        // Vuelve a la forma vieja donde se puede. Los efectivos devueltos
        // enteros no tenían fila que volver a poner, y los turnos recalculados
        // quedan recalculados: deshacer eso sería volver a inventar faltantes.
        DB::statement('UPDATE pagos_venta SET monto = recibido WHERE recibido IS NOT NULL');

        Schema::table('pagos_venta', function (Blueprint $table): void {
            $table->dropColumn('recibido');
        });
    }

    public function corregirDatos(): void
    {
        $this->netearPagos();

        DB::statement("UPDATE pagos_venta SET recibido = monto WHERE forma_pago = 'efectivo' AND recibido IS NULL");

        $this->recalcularTurnosCerrados();
    }

    /**
     * Ventas donde lo pagado supera el total: el exceso fue vuelto.
     */
    private function netearPagos(): void
    {
        $ventas = DB::table('ventas')
            ->join('pagos_venta', 'pagos_venta.venta_id', '=', 'ventas.id')
            ->groupBy('ventas.id', 'ventas.total')
            ->havingRaw('SUM(pagos_venta.monto) > ventas.total')
            ->selectRaw('ventas.id, ventas.total, SUM(pagos_venta.monto) AS pagado')
            ->orderBy('ventas.id')
            ->get();

        foreach ($ventas as $venta) {
            $vuelto = bcsub($this->n($venta->pagado), $this->n($venta->total), 2);

            $efectivos = DB::table('pagos_venta')
                ->where('venta_id', $venta->id)
                ->where('forma_pago', 'efectivo')
                ->orderByDesc('id')
                ->get(['id', 'monto', 'recibido']);

            foreach ($efectivos as $pago) {
                if (bccomp($vuelto, '0', 2) <= 0) {
                    break;
                }

                $entregado = $this->n($pago->recibido ?? $pago->monto);
                $monto = $this->n($pago->monto);
                $sale = bccomp($monto, $vuelto, 2) <= 0 ? $monto : $vuelto;
                $queda = bcsub($monto, $sale, 2);
                $vuelto = bcsub($vuelto, $sale, 2);

                if (bccomp($queda, '0', 2) === 0) {
                    // Todo ese efectivo se devolvió: en la caja no quedó nada.
                    DB::table('pagos_venta')->where('id', $pago->id)->delete();

                    continue;
                }

                DB::table('pagos_venta')->where('id', $pago->id)->update([
                    'monto'      => $queda,
                    'recibido'   => $entregado,
                    'updated_at' => Carbon::now(),
                ]);
            }

            if (bccomp($vuelto, '0', 2) > 0) {
                throw new RuntimeException(
                    "La venta {$venta->id} dio vuelto que su efectivo no cubre. No se corrigió nada: revisarla a mano."
                );
            }
        }
    }

    private function recalcularTurnosCerrados(): void
    {
        $turnos = DB::table('caja_sesiones')
            ->where('estado', 'cerrada')
            ->orderBy('id')
            ->get(['id', 'monto_apertura', 'monto_contado', 'diferencia',
                'total_efectivo', 'total_tarjeta', 'total_transferencia', 'total_otro']);

        foreach ($turnos as $turno) {
            $porForma = DB::table('pagos_venta')
                ->join('ventas', 'ventas.id', '=', 'pagos_venta.venta_id')
                ->where('ventas.caja_sesion_id', $turno->id)
                ->where('ventas.estado', 'cobrada')
                ->groupBy('pagos_venta.forma_pago')
                ->selectRaw('pagos_venta.forma_pago, SUM(pagos_venta.monto) AS total')
                ->pluck('total', 'forma_pago');

            $nuevos = [];

            foreach (['efectivo', 'tarjeta', 'transferencia', 'otro'] as $forma) {
                $nuevos['total_'.$forma] = bcadd($this->n($porForma[$forma] ?? '0'), '0', 2);
            }

            $nuevos['diferencia'] = $turno->monto_contado === null
                ? null
                : bcsub(
                    $this->n($turno->monto_contado),
                    bcadd($this->n($turno->monto_apertura), $nuevos['total_efectivo'], 2),
                    2,
                );

            $viejos = [];
            $cambiados = [];

            foreach ($nuevos as $columna => $valor) {
                $antes = $turno->{$columna} === null ? null : bcadd($this->n($turno->{$columna}), '0', 2);

                if ($antes !== $valor) {
                    $viejos[$columna] = $antes;
                    $cambiados[$columna] = $valor;
                }
            }

            if ($cambiados === []) {
                continue;
            }

            DB::table('caja_sesiones')->where('id', $turno->id)->update([
                ...$cambiados,
                'updated_at' => Carbon::now(),
            ]);

            DB::table('activity_log')->insert([
                'log_name'          => 'default',
                'description'       => self::MOTIVO,
                'subject_type'      => CajaSesion::class,
                'subject_id'        => $turno->id,
                'event'             => 'updated',
                'attribute_changes' => json_encode(['attributes' => $cambiados, 'old' => $viejos], JSON_THROW_ON_ERROR),
                'properties'        => json_encode(['motivo' => self::MOTIVO], JSON_THROW_ON_ERROR),
                'created_at'        => Carbon::now(),
                'updated_at'        => Carbon::now(),
            ]);
        }
    }

    /**
     * Lo que devuelve la base (NUMERIC llega como texto) listo para bcmath.
     * Propio y no App\Support\Dinero: una migración ya corrida no debe
     * cambiar de comportamiento porque mañana cambie una clase de la app.
     *
     * @return numeric-string
     */
    private function n(mixed $valor): string
    {
        $texto = is_scalar($valor) ? (string) $valor : '';

        if (! is_numeric($texto)) {
            throw new RuntimeException("Monto ilegible en la base: «{$texto}».");
        }

        return $texto;
    }
};
