<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Líneas de venta — SNAPSHOTS INMUTABLES (§8.4).
 *
 * Todo lo que describe el producto se congela al vender: descripción, precio,
 * tasa y COSTO. Si mañana sube el precio del latte, el reporte de márgenes de
 * la semana pasada NO cambia. Por eso hay `descripcion` aunque exista el JOIN
 * a la variante: el nombre del producto puede cambiar y el ticket impreso ya
 * decía otra cosa.
 *
 * ⚠️ `costo_unitario` se congela aunque hoy valga cero. Con C2 el costo lo
 * digita la dueña; si deja una variante en 0, el margen de esa venta queda mal
 * PARA SIEMPRE, porque esta tabla no se edita. El panel debe avisar qué
 * variantes tienen costo en cero ANTES de que empiecen a vender.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venta_lineas', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('venta_id')->constrained('ventas')->cascadeOnDelete();
            // restrict: una variante con ventas históricas no se borra.
            $table->foreignId('variante_id')->constrained('variantes')->restrictOnDelete();

            $table->string('descripcion')
                ->comment('Snapshot: cómo se llamaba el producto AL VENDER');
            $table->string('codigo_barra_usado', 64)->nullable()
                ->comment('Cuál de los códigos escaneó la cajera — sirve para auditar faltantes');

            $table->decimal('cantidad', 14, 3)
                ->comment('NUMERIC(14,3): v1 vende enteros, pero el tipo aguanta fraccionables sin migrar');
            $table->decimal('precio_unitario', 14, 2)
                ->comment('CON ISV incluido (§8.3 #2)');
            $table->decimal('descuento', 14, 2)->default(0);
            $table->decimal('tasa_isv', 5, 4);

            // Calculados HACIA ATRÁS: base = total / (1 + tasa), isv = total − base.
            // Nunca isv = base × tasa sumado: desvía el total un centavo y la
            // clienta reclama contra la etiqueta.
            $table->decimal('base', 14, 2);
            $table->decimal('isv', 14, 2);
            $table->decimal('total_linea', 14, 2);

            $table->decimal('costo_unitario', 14, 4)->default(0)
                ->comment('Snapshot del costo para el margen histórico');

            $table->unsignedSmallInteger('orden')->default(0);

            $table->timestamps();

            $table->index('venta_id');
            $table->index('variante_id');
        });

        DB::statement('
            ALTER TABLE venta_lineas
            ADD CONSTRAINT venta_lineas_cantidad_positiva CHECK (cantidad > 0),
            ADD CONSTRAINT venta_lineas_montos_no_negativos CHECK (
                precio_unitario >= 0 AND descuento >= 0 AND base >= 0
                AND isv >= 0 AND total_linea >= 0 AND costo_unitario >= 0
            ),
            ADD CONSTRAINT venta_lineas_tasa_valida CHECK (tasa_isv >= 0 AND tasa_isv <= 1)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('venta_lineas');
    }
};
