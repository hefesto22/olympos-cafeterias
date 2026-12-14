<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo se vende y cómo se compra cada presentación (14-dic-2026).
 *
 * Mauricio: "el cómo se vende y cómo llega, debería de haber para marcar cómo
 * se compra para que esté más claro". El fardo que llega pero se vende por
 * unidad: `se_vende` en false no sale en caja ni lleva precio; `se_compra` en
 * false no se ofrece en Entradas (la unidad siempre se puede recibir).
 *
 * Las dos nacen en true: todo lo que ya existe se sigue vendiendo y
 * comprando igual. Solo agrega columnas, no toca datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('variantes', function (Blueprint $table): void {
            $table->boolean('se_vende')->default(true)
                ->comment('Sale en caja y en la vitrina. False = solo se compra (14-dic-2026)');
            $table->boolean('se_compra')->default(true)
                ->comment('Se ofrece al recibir mercadería en Entradas (14-dic-2026)');
        });
    }

    public function down(): void
    {
        Schema::table('variantes', function (Blueprint $table): void {
            $table->dropColumn(['se_vende', 'se_compra']);
        });
    }
};
