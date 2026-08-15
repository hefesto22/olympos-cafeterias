<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Grupos de modificadores (D5, 15-ago-2026). CAPACIDAD UNIVERSAL DEL MOTOR.
 *
 * Espeja el patrón que `atributos` ya usa sobre `tipos_producto`, para que
 * adaptar un rubro nuevo siga siendo configuración y no código.
 *
 * Cafetería: "Tipo de leche", "Extras", "Preparación".
 * Perfumería: "Envoltura de regalo". Barbería: "Servicios adicionales".
 *
 * ── Frontera contra la explosión combinatoria (§8.2) ─────────────────────
 * Lo que cambia el precio BASE y se cuenta como SKU propio es ATRIBUTO que
 * genera variante (tamaño 8/12/16 oz). Lo que suma un cargo encima al vender
 * y no define un SKU es MODIFICADOR (leche de almendra, shot extra).
 *
 * Sin esa frontera: 3 tamaños × 4 leches × shot extra = 24 variantes por
 * bebida, justo lo que §8.2 prohíbe.
 *
 * `min_selecciones = 1` hace el grupo obligatorio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grupos_modificador', function (Blueprint $table): void {
            $table->id();

            $table->string('nombre');
            $table->string('slug')->unique();

            $table->unsignedSmallInteger('min_selecciones')->default(0)
                ->comment('1 o más = el grupo es obligatorio y la venta no cierra sin elegir');
            $table->unsignedSmallInteger('max_selecciones')->default(1)
                ->comment('1 = radio. Más de 1 = casillas múltiples');

            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('activo')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        DB::statement('
            ALTER TABLE grupos_modificador
            ADD CONSTRAINT grupos_modificador_rango_valido
            CHECK (max_selecciones >= 1 AND min_selecciones <= max_selecciones)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('grupos_modificador');
    }
};
