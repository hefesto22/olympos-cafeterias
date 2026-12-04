<?php

declare(strict_types=1);

use App\Enums\TipoCorrelativo;
use App\Models\Tienda;
use App\Services\Venta\SiguienteCorrelativoService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Devoluciones parciales (4-dic-2026).
 *
 * Decisiones de Mauricio:
 *  · El dinero sale en EFECTIVO de la caja abierta: el arqueo lo descuenta
 *    (`caja_sesiones.total_devuelto`).
 *  · Por línea se elige si el producto vuelve al estante (entra al kardex al
 *    costo con que salió, §16) o se va como dañado (no entra).
 *  · Si la venta fue con factura CAI, sale NOTA DE CRÉDITO con un CAI de uso
 *    `nota_credito`; si no hay uno vigente, constancia interna y aviso. Por
 *    eso `cais.uso` y un CAI activo POR USO, no por tienda.
 *  · La devolución no se anula ni se edita: es append-only como la venta.
 */
return new class extends Migration
{
    public function up(): void
    {
        // ── El kardex y los correlativos conocen el tipo nuevo ─────────────
        DB::statement('ALTER TABLE movimientos_inventario DROP CONSTRAINT movimientos_tipo_valido');
        DB::statement("
            ALTER TABLE movimientos_inventario
            ADD CONSTRAINT movimientos_tipo_valido CHECK (
                tipo IN ('entrada', 'venta', 'anulacion_venta', 'anulacion_entrada', 'ajuste', 'devolucion')
            )
        ");

        $tipos = implode("', '", TipoCorrelativo::valores());
        DB::statement('ALTER TABLE correlativos DROP CONSTRAINT correlativos_tipo_valido');
        DB::statement("ALTER TABLE correlativos ADD CONSTRAINT correlativos_tipo_valido CHECK (tipo IN ('{$tipos}'))");

        // ── CAI por uso: factura o nota de crédito ─────────────────────────
        Schema::table('cais', function (Blueprint $table): void {
            $table->string('uso', 20)->default('factura')
                ->comment('factura | nota_credito: el SAR autoriza un CAI por tipo de documento');
        });
        DB::statement("ALTER TABLE cais ADD CONSTRAINT cais_uso_valido CHECK (uso IN ('factura', 'nota_credito'))");
        DB::statement('DROP INDEX IF EXISTS cais_uno_activo_por_tienda');
        DB::statement('CREATE UNIQUE INDEX cais_uno_activo_por_tienda_y_uso ON cais (tienda_id, uso) WHERE activo');

        // ── La caja sabe cuánto efectivo salió por devoluciones ────────────
        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->decimal('total_devuelto', 14, 2)->default(0)
                ->comment('Efectivo que salió por devoluciones en el turno (4-dic-2026)');
        });

        Schema::create('devoluciones', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->foreignId('venta_id')->constrained('ventas')->restrictOnDelete();
            $table->foreignId('caja_sesion_id')->constrained('caja_sesiones')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('numero', 30);
            $table->date('fecha_operacion');
            $table->text('motivo');

            $table->decimal('base_imponible', 14, 2);
            $table->decimal('isv', 14, 2);
            $table->decimal('total', 14, 2);
            $table->decimal('costo_repuesto', 14, 2)->default(0)
                ->comment('Valor que volvió al inventario (lo dañado no vuelve)');

            // Nota de crédito: snapshot del CAI, igual que la venta (§8.4).
            $table->foreignId('cai_id')->nullable()->constrained('cais')->restrictOnDelete();
            $table->string('numero_fiscal', 30)->nullable();
            $table->string('cai_codigo', 60)->nullable();
            $table->string('cai_rango_desde', 30)->nullable();
            $table->string('cai_rango_hasta', 30)->nullable();
            $table->date('cai_fecha_limite')->nullable();

            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();

            $table->unique(['tienda_id', 'numero']);
            $table->index('venta_id');
            $table->index('caja_sesion_id');
            $table->index(['tienda_id', 'fecha_operacion']);
        });

        DB::statement('
            ALTER TABLE devoluciones
            ADD CONSTRAINT devoluciones_montos_validos CHECK (total > 0 AND base_imponible >= 0 AND isv >= 0 AND costo_repuesto >= 0),
            ADD CONSTRAINT devoluciones_desglose_cuadra CHECK (base_imponible + isv = total)
        ');

        Schema::create('devolucion_lineas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('devolucion_id')->constrained('devoluciones')->cascadeOnDelete();
            $table->foreignId('venta_linea_id')->constrained('venta_lineas')->restrictOnDelete();
            $table->foreignId('variante_id')->constrained('variantes')->restrictOnDelete();
            $table->string('descripcion');
            $table->decimal('cantidad', 14, 3);
            $table->decimal('tasa_isv', 6, 4);
            $table->decimal('base', 14, 2);
            $table->decimal('isv', 14, 2);
            $table->decimal('total', 14, 2);
            $table->decimal('costo_unitario', 14, 4);
            $table->boolean('al_estante')->default(true)
                ->comment('false = dañado: no vuelve al inventario');
            $table->timestamps();

            $table->index('devolucion_id');
            $table->index('venta_linea_id');
        });

        DB::statement('
            ALTER TABLE devolucion_lineas
            ADD CONSTRAINT devolucion_lineas_cantidad_positiva CHECK (cantidad > 0),
            ADD CONSTRAINT devolucion_lineas_desglose_cuadra CHECK (base + isv = total)
        ');

        // Las tiendas que ya existen necesitan su correlativo de devolución.
        foreach (Tienda::query()->get() as $tienda) {
            app(SiguienteCorrelativoService::class)->configurarTodos($tienda);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('devolucion_lineas');
        Schema::dropIfExists('devoluciones');

        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->dropColumn('total_devuelto');
        });

        DB::statement('DROP INDEX IF EXISTS cais_uno_activo_por_tienda_y_uso');
        DB::statement('ALTER TABLE cais DROP CONSTRAINT IF EXISTS cais_uso_valido');
        Schema::table('cais', function (Blueprint $table): void {
            $table->dropColumn('uso');
        });
        DB::statement('CREATE UNIQUE INDEX cais_uno_activo_por_tienda ON cais (tienda_id) WHERE activo');

        DB::table('correlativos')->where('tipo', 'devolucion')->delete();
        DB::statement('ALTER TABLE correlativos DROP CONSTRAINT correlativos_tipo_valido');
        DB::statement("ALTER TABLE correlativos ADD CONSTRAINT correlativos_tipo_valido CHECK (tipo IN ('ticket', 'cai', 'compra', 'ajuste', 'traslado'))");

        DB::statement('ALTER TABLE movimientos_inventario DROP CONSTRAINT movimientos_tipo_valido');
        DB::statement("
            ALTER TABLE movimientos_inventario
            ADD CONSTRAINT movimientos_tipo_valido CHECK (
                tipo IN ('entrada', 'venta', 'anulacion_venta', 'anulacion_entrada', 'ajuste')
            )
        ");
    }
};
