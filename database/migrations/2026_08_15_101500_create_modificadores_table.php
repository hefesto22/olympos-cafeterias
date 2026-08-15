<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modificadores concretos de un grupo (D5).
 *
 * "Leche de almendra +L 20", "Shot extra +L 15", "Sin azúcar +L 0".
 *
 * ── precio_extra INCLUYE ISV ─────────────────────────────────────────────
 * Misma regla dura que `variantes.precio_venta` (§8.3 #2): la etiqueta dice
 * lo que la clienta paga. El desglose se calcula hacia atrás sobre el total
 * de la línea CON los modificadores incluidos, jamás por separado — si se
 * desglosa aparte, el redondeo desvía el total un centavo.
 *
 * ── El modificador NO tiene tasa propia ──────────────────────────────────
 * Hereda la `tasa_isv` de la variante de la línea. Un shot extra sobre un
 * café al 15% va al 15%; sobre una cerveza al 18% va al 18%.
 *
 * ── NO descuenta existencia en v1 ────────────────────────────────────────
 * Consecuencia directa de C1: no hay recetas ni insumos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modificadores', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('grupo_modificador_id')
                ->constrained('grupos_modificador')->cascadeOnDelete();

            $table->string('nombre');
            $table->decimal('precio_extra', 14, 2)->default(0)
                ->comment('CON ISV INCLUIDO. 0 = opción sin cargo, como "sin azúcar"');

            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('activo')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['grupo_modificador_id', 'nombre']);
            $table->index(['grupo_modificador_id', 'activo', 'orden']);
        });

        DB::statement('
            ALTER TABLE modificadores
            ADD CONSTRAINT modificadores_precio_no_negativo
            CHECK (precio_extra >= 0)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('modificadores');
    }
};
