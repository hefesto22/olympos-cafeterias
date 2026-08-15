<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Atributos de un tipo de producto (§8.2).
 *
 * `genera_variante` es LA PRIMERA PREGUNTA al modelar cualquier rubro nuevo:
 *
 *  - true  → cada combinación produce una variante con su SKU, su precio y
 *            su costo propios. Ej: Tamaño (8/12/16 oz).
 *  - false → es solo ficha informativa del producto y NO multiplica nada.
 *            Ej: Origen del grano, Nivel de tueste, Notas olfativas.
 *
 * Esa distinción es la que evita la explosión combinatoria.
 *
 * Frontera con los modificadores (D5): lo que cambia el precio BASE y define
 * un SKU es atributo; lo que suma un cargo encima al momento de vender
 * (shot extra, leche de almendra) es MODIFICADOR, no atributo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atributos', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tipo_producto_id')
                ->constrained('tipos_producto')->cascadeOnDelete();

            $table->string('nombre');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('genera_variante')->default(true)
                ->comment('true = multiplica el inventario en variantes. false = solo ficha informativa');

            $table->timestamps();

            $table->unique(['tipo_producto_id', 'nombre']);
            $table->index(['tipo_producto_id', 'genera_variante', 'orden']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atributos');
    }
};
