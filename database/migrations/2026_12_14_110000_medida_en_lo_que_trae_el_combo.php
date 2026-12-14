<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El tamaño de cada cosa que trae un combo (14-dic-2026).
 *
 * Mauricio: "ella compra la promoción a 1,000 y no le dicen en cuánto sale
 * cada una; el acondicionador tiene 300 ml y el champú 700: que calcule
 * cuánto sale cada ml y a ese costo cada botella". Con el tamaño de todos,
 * el costo del combo se reparte por tamaño; sin él, como antes, según el
 * precio de cada uno suelto. Solo agrega una columna, no toca datos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('variante_componentes', function (Blueprint $table): void {
            $table->decimal('medida', 14, 3)->nullable()
                ->comment('Tamaño de cada uno (ml o g): reparte el costo del combo por tamaño (14-dic-2026)');
        });
    }

    public function down(): void
    {
        Schema::table('variante_componentes', function (Blueprint $table): void {
            $table->dropColumn('medida');
        });
    }
};
