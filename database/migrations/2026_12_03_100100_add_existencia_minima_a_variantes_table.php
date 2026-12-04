<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Existencia mínima por producto (3-dic-2026, supermercado de Cololaca).
 *
 * "Alertas de productos agotados o por agotarse": la dueña fija cuánto es lo
 * mínimo que quiere tener de cada cosa, y cuando el estante baja de ahí el
 * escritorio y Existencias lo avisan para pedir a tiempo.
 *
 * Vive en la variante BASE (la que lleva la existencia, §8.2): el fardo se
 * cuenta en unidades, y el mínimo también. Es uno solo para todas las
 * sucursales; si algún día cada una necesita el suyo, se mueve a una tabla
 * por tienda sin tocar a quien lo lee (Existencia::porAgotarse()).
 *
 * NULL = sin mínimo: no avisa. Cero no es lo mismo que NULL: con mínimo 0 solo
 * avisa cuando se agota, que ya lo hace el filtro de agotados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('variantes', function (Blueprint $table): void {
            $table->decimal('existencia_minima', 14, 3)->nullable()->after('factor_base')
                ->comment('Debajo de esto, avisa por agotarse. NULL = sin aviso. En la unidad de la base');
        });

        DB::statement('
            ALTER TABLE variantes
            ADD CONSTRAINT variantes_existencia_minima_valida
            CHECK (existencia_minima IS NULL OR existencia_minima >= 0)
        ');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE variantes DROP CONSTRAINT IF EXISTS variantes_existencia_minima_valida');

        Schema::table('variantes', function (Blueprint $table): void {
            $table->dropColumn('existencia_minima');
        });
    }
};
