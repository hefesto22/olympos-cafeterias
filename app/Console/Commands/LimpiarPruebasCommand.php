<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\EstadoCajaSesion;
use App\Models\AbonoCredito;
use App\Models\CajaSesion;
use App\Models\Carrito;
use App\Models\Devolucion;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\Gasto;
use App\Models\Lote;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\Variante;
use App\Models\Venta;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deja la tienda en cero ANTES de abrir (5-dic-2026): "dejemos limpio lo de
 * la venta de prueba, que no quede registro".
 *
 * Es la única excepción a "una venta no se borra, se anula" (§3), y por eso
 * está encerrada: solo sirve mientras la tienda no ha operado de verdad.
 *
 *   · No corre con un turno de caja abierto.
 *   · No corre si hay ventas de hace más de 7 días: eso ya es operación.
 *   · No corre si alguna venta llevó número fiscal del CAI: ese número ya
 *     existe para el SAR y no se puede deshacer.
 *   · Pregunta antes, mostrando cuánto va a borrar.
 *
 * Borra ventas, devoluciones, turnos, entradas, existencias, kardex, lotes,
 * gastos, créditos y abonos; deja el catálogo, los clientes, los usuarios y
 * la configuración. Los correlativos vuelven a cero: el primer ticket real es
 * el 000001. Con --producto borra además ese producto de prueba.
 *
 * Antes: respaldo (instalacion/windows/respaldo.ps1).
 */
final class LimpiarPruebasCommand extends Command
{
    protected $signature = 'pos:limpiar-pruebas
        {--producto=* : Nombre exacto de un producto de prueba para borrarlo también}
        {--force : Sin preguntar (para pruebas automáticas)}';

    protected $description = 'Borra las ventas y movimientos de prueba antes de abrir la tienda';

    private const DIAS_MAXIMOS = 7;

    public function handle(): int
    {
        if (CajaSesion::query()->where('estado', EstadoCajaSesion::Abierta)->exists()) {
            $this->error('Hay un turno de caja abierto. Cerralo primero.');

            return self::FAILURE;
        }

        $vieja = Venta::query()->min('fecha_operacion');

        if ($vieja !== null && Carbon::parse((string) $vieja)->lt(Carbon::today()->subDays(self::DIAS_MAXIMOS))) {
            $this->error('Hay ventas de hace más de '.self::DIAS_MAXIMOS.' días: eso ya no es prueba. No se borra nada.');

            return self::FAILURE;
        }

        if (Venta::query()->whereNotNull('numero_fiscal')->exists()) {
            $this->error('Hay ventas con número de factura del CAI: esos números ya existen para el SAR. No se borra nada.');

            return self::FAILURE;
        }

        /** @var list<string> $nombres */
        $nombres = array_values(array_filter(array_map(
            static fn (mixed $nombre): string => trim((string) $nombre),
            (array) $this->option('producto'),
        )));
        $productos = $nombres === []
            ? collect()
            : DB::table('productos')->whereIn(DB::raw('lower(nombre)'), array_map('mb_strtolower', $nombres))->pluck('id');

        $this->table(['Qué', 'Cuántos'], [
            ['Ventas', Venta::query()->count()],
            ['Devoluciones', Devolucion::query()->count()],
            ['Turnos de caja', CajaSesion::query()->count()],
            ['Entradas de mercadería', Entrada::query()->count()],
            ['Existencias', Existencia::query()->count()],
            ['Movimientos de kardex', MovimientoInventario::query()->count()],
            ['Lotes', Lote::query()->count()],
            ['Gastos', Gasto::query()->count()],
            ['Abonos a crédito', AbonoCredito::query()->count()],
            ['Productos de prueba', $productos->count()],
        ]);

        if ($nombres !== [] && $productos->count() !== count($nombres)) {
            $this->warn('Alguno de los productos no existe con ese nombre exacto: '.implode(', ', $nombres));
        }

        if (! $this->option('force') && ! $this->confirm('¿Borrar todo esto para siempre? (antes hiciste el respaldo)')) {
            $this->info('No se borró nada.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($productos): void {
            // Los dos libros append-only se abren solo dentro de esta transacción.
            DB::statement('ALTER TABLE movimientos_inventario DISABLE TRIGGER movimientos_inventario_append_only');
            DB::statement('ALTER TABLE movimientos_credito DISABLE TRIGGER movimientos_credito_append_only');

            foreach ([
                'movimientos_credito', 'abonos_credito',
                'lote_movimientos', 'devolucion_lineas', 'devoluciones',
                'pagos_venta', 'venta_linea_modificadores', 'venta_linea_componentes', 'venta_lineas', 'ventas', 'carritos',
                'movimientos_inventario', 'lotes', 'existencias', 'entrada_lineas', 'entradas',
                'gastos', 'caja_sesiones',
            ] as $tabla) {
                DB::table($tabla)->delete();
            }

            DB::statement('ALTER TABLE movimientos_inventario ENABLE TRIGGER movimientos_inventario_append_only');
            DB::statement('ALTER TABLE movimientos_credito ENABLE TRIGGER movimientos_credito_append_only');

            DB::table('clientes')->update(['saldo_credito' => 0]);

            // El primer ticket real es el 000001. El CAI no se toca: su
            // numeración la autoriza el SAR (y arriba se verificó que no se usó).
            DB::table('correlativos')->update(['ultimo_numero' => 0]);

            if ($productos->isNotEmpty()) {
                // Primero los empaques: apuntan a su presentación principal.
                $variantes = DB::table('variantes')->whereIn('producto_id', $productos)->pluck('id');
                DB::table('imagenes')->where('imageable_type', (new Producto)->getMorphClass())->whereIn('imageable_id', $productos)->delete();
                DB::table('imagenes')->where('imageable_type', (new Variante)->getMorphClass())->whereIn('imageable_id', $variantes)->delete();
                DB::table('variantes')->whereIn('id', $variantes)->whereNotNull('variante_base_id')->delete();
                DB::table('variantes')->whereIn('id', $variantes)->delete();
                DB::table('productos')->whereIn('id', $productos)->delete();
            }

            // Que tampoco quede en la bitácora.
            $bitacora = (string) config('activitylog.table_name', 'activity_log');

            if (Schema::hasTable($bitacora)) {
                DB::table($bitacora)->whereIn('subject_type', [
                    Venta::class, CajaSesion::class, Entrada::class, Gasto::class, Devolucion::class,
                    AbonoCredito::class, Carrito::class, Existencia::class, Lote::class,
                ])->delete();
            }
        });

        $this->info('Listo: la tienda quedó en cero. El primer ticket real será el 000001.');

        return self::SUCCESS;
    }
}
