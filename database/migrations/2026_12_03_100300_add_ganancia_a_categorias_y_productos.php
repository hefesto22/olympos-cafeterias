<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ganancia sobre el costo, para sugerir el precio de venta (3-dic-2026).
 *
 * "Ingresar el costo de compra y calcular automáticamente el precio de
 * venta". Se fija por CATEGORÍA (todos los aceites al 20 %) y un producto
 * puede tener la suya (el azúcar, regulada, al 8 %). NULL = sin sugerencia.
 *
 * Es un porcentaje SOBRE EL COSTO, como se dice en el mostrador: "le gano el
 * 20 % a lo que me costó" → costo L 100, precio L 120 más ISV. No es el margen
 * sobre el precio que muestra Existencias (ese daría 16.7 %).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['categorias', 'productos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $table): void {
                $table->decimal('ganancia', 6, 2)->nullable()
                    ->comment('% sobre el costo para sugerir el precio. NULL = sin sugerencia');
            });

            DB::statement("
                ALTER TABLE {$tabla}
                ADD CONSTRAINT {$tabla}_ganancia_valida
                CHECK (ganancia IS NULL OR (ganancia >= 0 AND ganancia <= 1000))
            ");
        }
    }

    public function down(): void
    {
        foreach (['categorias', 'productos'] as $tabla) {
            DB::statement("ALTER TABLE {$tabla} DROP CONSTRAINT IF EXISTS {$tabla}_ganancia_valida");

            Schema::table($tabla, function (Blueprint $table): void {
                $table->dropColumn('ganancia');
            });
        }
    }
};
