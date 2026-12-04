<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lotes y vencimientos (4-dic-2026).
 *
 * "Controlar vencimientos y productos dañados". Decisión de Mauricio: el lote
 * guarda CANTIDAD y FECHA, no costo. El costo de lo vendido sigue siendo el
 * promedio ponderado (§8.3 #7, golden §9.C9.2): los márgenes no cambian y el
 * kardex no se toca.
 *
 *  · Solo los productos marcados `controla_vencimiento` llevan lotes.
 *  · El lote vive sobre la variante BASE, en unidades base, igual que la
 *    existencia: el fardo vendido saca 24 de los lotes de la Coca suelta.
 *  · Al vender se saca primero lo que vence antes (FEFO), y lo ya vencido al
 *    final: se queda a la vista para darlo de baja.
 *  · `lote_movimientos` es el detalle de qué movimiento del kardex tocó qué
 *    lote. Con eso una anulación o una devolución repone el MISMO lote del que
 *    salió (`repone_id`), no uno cualquiera.
 *  · La suma de los lotes puede ser MENOR que la existencia: lo que entró por
 *    un ajuste o antes de marcar el producto queda "sin lote". Nunca mayor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table): void {
            $table->boolean('controla_vencimiento')->default(false)
                ->comment('Pide fecha de vencimiento al entrar y lleva lotes (FEFO)');
        });

        Schema::table('entrada_lineas', function (Blueprint $table): void {
            $table->date('fecha_vencimiento')->nullable();
            $table->string('lote', 40)->nullable()->comment('Lote del fabricante, si viene impreso');
        });

        Schema::create('lotes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            // Siempre la variante BASE.
            $table->foreignId('variante_id')->constrained('variantes')->restrictOnDelete();
            $table->foreignId('entrada_id')->nullable()->constrained('entradas')->restrictOnDelete();
            $table->string('codigo', 40)->nullable();
            $table->date('fecha_vencimiento');
            $table->decimal('cantidad_inicial', 14, 3);
            $table->decimal('restante', 14, 3);
            $table->timestamps();

            $table->index(['tienda_id', 'variante_id', 'fecha_vencimiento']);
        });

        DB::statement('
            ALTER TABLE lotes
            ADD CONSTRAINT lotes_cantidad_inicial_positiva CHECK (cantidad_inicial > 0),
            ADD CONSTRAINT lotes_restante_valido CHECK (restante >= 0)
        ');

        // Lo que los avisos consultan todo el día: lo que queda y su fecha.
        DB::statement('CREATE INDEX lotes_con_restante ON lotes (fecha_vencimiento) WHERE restante > 0');

        Schema::create('lote_movimientos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lote_id')->constrained('lotes')->restrictOnDelete();
            $table->foreignId('movimiento_inventario_id')->constrained('movimientos_inventario')->restrictOnDelete();
            $table->decimal('cantidad', 14, 3)->comment('Con signo: + entra al lote, − sale');
            // La salida que esta reposición devuelve (anulación o devolución).
            $table->foreignId('repone_id')->nullable()->constrained('lote_movimientos')->restrictOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index('lote_id');
            $table->index('movimiento_inventario_id');
            $table->index('repone_id');
        });

        DB::statement('ALTER TABLE lote_movimientos ADD CONSTRAINT lote_movimientos_cantidad_no_cero CHECK (cantidad <> 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('lote_movimientos');
        Schema::dropIfExists('lotes');

        Schema::table('entrada_lineas', function (Blueprint $table): void {
            $table->dropColumn(['fecha_vencimiento', 'lote']);
        });

        Schema::table('productos', function (Blueprint $table): void {
            $table->dropColumn('controla_vencimiento');
        });
    }
};
