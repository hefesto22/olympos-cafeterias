<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Valores posibles de un atributo (§8.2).
 *
 * "8 oz", "12 oz", "16 oz" para Tamaño. "Negro", "Rojo" para Color.
 * Datos, nunca enums: sembrar un rubro nuevo no toca código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('atributo_valores', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('atributo_id')
                ->constrained('atributos')->cascadeOnDelete();

            $table->string('valor');
            $table->unsignedSmallInteger('orden')->default(0)
                ->comment('8 oz antes que 12 oz: el orden alfabético mentiría');

            $table->timestamps();

            $table->unique(['atributo_id', 'valor']);
            $table->index(['atributo_id', 'orden']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('atributo_valores');
    }
};
