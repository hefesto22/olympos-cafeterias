<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué combinación de valores define cada variante.
 *
 * Es la fuente de verdad; `variantes.clave_atributos` es su resumen
 * desnormalizado, y existe solo porque Postgres no puede imponer un único
 * sobre un conjunto de filas. Los dos se escriben en la misma transacción.
 *
 * restrictOnDelete en atributo_valor_id a propósito: borrar "12 oz" cuando
 * hay variantes vendiéndose debe fallar, no dejar variantes huérfanas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variante_valores', function (Blueprint $table): void {
            $table->foreignId('variante_id')
                ->constrained('variantes')->cascadeOnDelete();
            $table->foreignId('atributo_valor_id')
                ->constrained('atributo_valores')->restrictOnDelete();

            $table->primary(['variante_id', 'atributo_valor_id']);
            $table->index('atributo_valor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variante_valores');
    }
};
