<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unidades de medida. DATO SEMBRADO (§1.1).
 *
 * v1 vende en ENTEROS (§8.2). Las unidades fraccionables por peso son
 * alcance nuevo (§1.3) y por eso NO hay bandera de fracción todavía:
 * agregar una columna que nadie usa es adivinar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unidades', function (Blueprint $table): void {
            $table->id();
            $table->string('nombre');
            $table->string('abreviatura', 10);
            $table->timestamps();

            $table->unique('nombre');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unidades');
    }
};
