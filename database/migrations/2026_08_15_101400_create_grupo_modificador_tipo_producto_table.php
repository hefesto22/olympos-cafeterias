<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué grupos de modificadores aplican a qué tipos de producto.
 *
 * MUCHOS A MUCHOS a propósito: el grupo "Tipo de leche" sirve igual a
 * "Bebida caliente" y a "Bebida fría" sin duplicar los datos. Si colgara
 * directo del tipo, habría que sembrar la misma lista de leches dos veces
 * y mantenerlas sincronizadas a mano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grupo_modificador_tipo_producto', function (Blueprint $table): void {
            $table->foreignId('grupo_modificador_id')
                ->constrained('grupos_modificador')->cascadeOnDelete();
            $table->foreignId('tipo_producto_id')
                ->constrained('tipos_producto')->cascadeOnDelete();

            $table->unsignedSmallInteger('orden')->default(0)
                ->comment('Orden del grupo dentro de ese tipo. Puede diferir entre tipos');

            $table->primary(
                ['grupo_modificador_id', 'tipo_producto_id'],
                'grupo_mod_tipo_producto_primary'
            );
            $table->index('tipo_producto_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grupo_modificador_tipo_producto');
    }
};
