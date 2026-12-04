<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Presentaciones que comparten existencia (13-oct-2026).
 *
 * La Coca suelta y el fardo de 24 son dos variantes —cada una con su código,
 * su precio y su SKU— pero UNA sola existencia: vender un fardo descuenta 24
 * Cocas, y comprar 10 fardos al distribuidor suma 240.
 *
 *   variante_base_id  → la presentación que lleva la existencia (la Coca suelta)
 *   factor_base       → cuántas de esa base trae esta presentación (24)
 *
 * Una variante SIN base lleva su propia existencia (factor 1). Solo hay un
 * nivel: la base de una presentación no puede tener base a su vez — si no,
 * un "caja de 4 fardos" obligaría a resolver cadenas en el camino caliente de
 * la venta. Eso y que la base sea del MISMO producto lo valida el servicio;
 * acá quedan las reglas que la base sí puede imponer sola.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('variantes', function (Blueprint $table): void {
            $table->foreignId('variante_base_id')->nullable()->after('controla_existencia')
                ->comment('Presentación que lleva la existencia. Null = esta variante lleva la suya')
                ->constrained('variantes')->restrictOnDelete();
            $table->decimal('factor_base', 14, 3)->default(1)->after('variante_base_id')
                ->comment('Cuántas unidades de la base trae esta presentación. 24 en un fardo de 24');

            $table->index('variante_base_id');
        });

        DB::statement('
            ALTER TABLE variantes
            ADD CONSTRAINT variantes_factor_positivo CHECK (factor_base > 0),
            ADD CONSTRAINT variantes_base_no_es_ella_misma CHECK (variante_base_id IS NULL OR variante_base_id <> id),
            ADD CONSTRAINT variantes_sin_base_factor_uno CHECK (variante_base_id IS NOT NULL OR factor_base = 1)
        ');
    }

    public function down(): void
    {
        DB::statement('
            ALTER TABLE variantes
            DROP CONSTRAINT IF EXISTS variantes_factor_positivo,
            DROP CONSTRAINT IF EXISTS variantes_base_no_es_ella_misma,
            DROP CONSTRAINT IF EXISTS variantes_sin_base_factor_uno
        ');

        Schema::table('variantes', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('variante_base_id');
            $table->dropColumn('factor_base');
        });
    }
};
