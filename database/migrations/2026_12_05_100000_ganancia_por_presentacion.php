<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La ganancia sale de la categoría y baja a la presentación (5-dic-2026).
 *
 * "Si cada producto ya tiene su propia ganancia sobre el costo no tiene
 * sentido que la tenga en categorías… si compra la arroba o el quintal quizás
 * no sea el 20 % sino el 18 o el 15".
 *
 *   producto.ganancia  → la general del producto (el 20 % de la libra)
 *   variante.ganancia  → la de esa presentación (el 15 % del quintal).
 *                        NULL = usa la del producto.
 *
 * Antes de quitar la columna de categorías, cada producto SIN ganancia propia
 * se queda con la de su categoría: ningún precio sugerido cambia por esta
 * migración.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('variantes', function (Blueprint $table): void {
            $table->decimal('ganancia', 6, 2)->nullable()
                ->comment('% sobre el costo de ESTA presentación. NULL = la del producto');
        });

        DB::statement('
            ALTER TABLE variantes
            ADD CONSTRAINT variantes_ganancia_valida
            CHECK (ganancia IS NULL OR (ganancia >= 0 AND ganancia <= 1000))
        ');

        DB::statement('
            UPDATE productos
               SET ganancia = categorias.ganancia
              FROM categorias
             WHERE categorias.id = productos.categoria_id
               AND productos.ganancia IS NULL
               AND categorias.ganancia IS NOT NULL
        ');

        DB::statement('ALTER TABLE categorias DROP CONSTRAINT IF EXISTS categorias_ganancia_valida');

        Schema::table('categorias', function (Blueprint $table): void {
            $table->dropColumn('ganancia');
        });
    }

    /**
     * Vuelve la columna de categorías vacía: lo que se copió a los productos
     * se queda en los productos, que es donde manda.
     */
    public function down(): void
    {
        Schema::table('categorias', function (Blueprint $table): void {
            $table->decimal('ganancia', 6, 2)->nullable()
                ->comment('% sobre el costo para sugerir el precio. NULL = sin sugerencia');
        });

        DB::statement('
            ALTER TABLE categorias
            ADD CONSTRAINT categorias_ganancia_valida
            CHECK (ganancia IS NULL OR (ganancia >= 0 AND ganancia <= 1000))
        ');

        DB::statement('ALTER TABLE variantes DROP CONSTRAINT IF EXISTS variantes_ganancia_valida');

        Schema::table('variantes', function (Blueprint $table): void {
            $table->dropColumn('ganancia');
        });
    }
};
