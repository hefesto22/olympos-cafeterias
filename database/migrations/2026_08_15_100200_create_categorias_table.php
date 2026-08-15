<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Árbol de categorías del catálogo. DATO SEMBRADO, no enum (§1.1).
 *
 * Cafetería: Café espresso, Café de filtro, Tés e infusiones, Frappés,
 * Repostería, Desayunos, Sándwiches, Embotellados, Café en grano.
 * Perfumería sembrará las suyas sin tocar una línea de código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categorias', function (Blueprint $table): void {
            $table->id();

            // ⚠️ comment() va ANTES de constrained(): foreignId() devuelve un
            // ForeignIdColumnDefinition (que sí lo tiene), pero constrained()
            // pasa a ForeignKeyDefinition, que no.
            $table->foreignId('parent_id')->nullable()
                ->comment('Categoría padre. Null = raíz del árbol')
                ->constrained('categorias')->nullOnDelete();

            $table->string('nombre');
            $table->string('slug')->unique();
            $table->unsignedSmallInteger('orden')->default(0)
                ->comment('Orden de aparición en el menú web y en la pantalla de venta');
            $table->boolean('activa')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['activa', 'orden']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('categorias');
    }
};
