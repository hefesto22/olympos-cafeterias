<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Entradas de mercadería (13-oct-2026).
 *
 * Mauricio, para la abarrotería: "solo entradas". Sin orden de compra formal
 * ni proveedores como catálogo: llega el camión, se anota qué trajo, cuánto
 * costó y la factura del proveedor. El precio de venta NO sale de acá: lo
 * pone la dueña en cada producto.
 *
 * Una entrada registrada NO se edita (§9.D4): se anula con motivo, y la
 * anulación saca del inventario lo que la entrada había metido.
 *
 * `fecha_operacion` la elige quien registra (la factura del proveedor puede
 * ser de ayer) y la asigna PHP, nunca un default de Postgres (§7.5).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entradas', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->string('numero', 30)
                ->comment('Correlativo de compra de la tienda (§8.3 #10)');
            $table->date('fecha_operacion');

            $table->string('proveedor')->nullable();
            $table->string('documento_proveedor', 60)->nullable()
                ->comment('Número de la factura o nota del proveedor');

            $table->decimal('total', 14, 2)->default(0);

            $table->string('estado', 12)->default('registrada');
            $table->text('notas')->nullable();

            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('anulada_en')->nullable();
            $table->foreignId('anulada_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('motivo_anulacion')->nullable();

            $table->timestamps();

            $table->unique(['tienda_id', 'numero']);
            $table->index(['tienda_id', 'fecha_operacion']);
        });

        DB::statement("
            ALTER TABLE entradas
            ADD CONSTRAINT entradas_estado_valido CHECK (estado IN ('registrada', 'anulada')),
            ADD CONSTRAINT entradas_anulada_tiene_motivo CHECK (
                estado <> 'anulada' OR (motivo_anulacion IS NOT NULL AND anulada_en IS NOT NULL AND anulada_por IS NOT NULL)
            ),
            ADD CONSTRAINT entradas_total_no_negativo CHECK (total >= 0)
        ");

        Schema::create('entrada_lineas', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('entrada_id')->constrained('entradas')->cascadeOnDelete();
            // La presentación que trajo el proveedor: 10 FARDOS, no 240 Cocas.
            // El kardex se encarga de convertir a la base.
            $table->foreignId('variante_id')->constrained('variantes')->restrictOnDelete();

            $table->string('descripcion')
                ->comment('Snapshot: cómo se llamaba al registrar la entrada');
            $table->decimal('cantidad', 14, 3);
            $table->decimal('costo_unitario', 14, 4)
                ->comment('Lo que costó CADA presentación (cada fardo)');
            $table->decimal('subtotal', 14, 2);

            $table->timestamps();

            $table->index('entrada_id');
            $table->index('variante_id');
        });

        DB::statement('
            ALTER TABLE entrada_lineas
            ADD CONSTRAINT entrada_lineas_cantidad_positiva CHECK (cantidad > 0),
            ADD CONSTRAINT entrada_lineas_montos_no_negativos CHECK (costo_unitario >= 0 AND subtotal >= 0)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('entrada_lineas');
        Schema::dropIfExists('entradas');
    }
};
