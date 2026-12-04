<?php

declare(strict_types=1);

use App\Enums\CategoriaGasto;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Gastos del negocio (13-oct-2026).
 *
 * Mauricio: "solo registro". NO salen del efectivo de la caja ni tocan el
 * arqueo: se anotan para que el reporte diga cuánto quedó de verdad
 * (margen bruto − gastos). Si un día la caja paga el flete, eso es otra
 * decisión, con su propio análisis.
 *
 * Dinero registrado: no se edita ni se borra, se anula con motivo (§13.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gastos', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->date('fecha_operacion')->comment('§7.5: la fecha del gasto, la elige quien lo registra');

            $table->string('categoria', 20);
            $table->string('concepto');
            $table->decimal('monto', 14, 2);
            $table->string('pagado_a')->nullable()->comment('A quién se le pagó');
            $table->string('documento', 60)->nullable()->comment('Factura o recibo del gasto');

            $table->string('estado', 12)->default('registrado');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('anulado_en')->nullable();
            $table->foreignId('anulado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('motivo_anulacion')->nullable();

            $table->timestamps();

            $table->index(['tienda_id', 'fecha_operacion']);
        });

        $categorias = implode("', '", CategoriaGasto::valores());

        DB::statement("
            ALTER TABLE gastos
            ADD CONSTRAINT gastos_categoria_valida CHECK (categoria IN ('{$categorias}')),
            ADD CONSTRAINT gastos_monto_positivo CHECK (monto > 0),
            ADD CONSTRAINT gastos_estado_valido CHECK (estado IN ('registrado', 'anulado')),
            ADD CONSTRAINT gastos_anulado_tiene_motivo CHECK (
                estado <> 'anulado' OR (motivo_anulacion IS NOT NULL AND anulado_en IS NOT NULL AND anulado_por IS NOT NULL)
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('gastos');
    }
};
