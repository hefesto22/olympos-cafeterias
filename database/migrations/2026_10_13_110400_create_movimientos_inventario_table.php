<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * KARDEX — la verdad del inventario (§8.4). APPEND-ONLY.
 *
 * Nada toca la existencia sin dejar una fila acá: ni la venta, ni la entrada,
 * ni la anulación, ni el ajuste. Una fila no se edita ni se borra: se corrige
 * con otra fila de signo contrario.
 *
 * Eso no queda librado a la disciplina: un trigger rechaza UPDATE y DELETE.
 * Un `->delete()` olvidado en un seeder o en un tinker a las once de la noche
 * es exactamente cómo un kardex deja de cuadrar con la existencia.
 *
 * Cada movimiento guarda la existencia, el valor y el promedio que dejó: el
 * kardex de un producto se lee de corrido sin recalcular nada.
 *
 * Siempre sobre la variante BASE: el fardo vendido aparece como −24 de la Coca
 * suelta, con la referencia a la venta que lo explica.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movimientos_inventario', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->foreignId('variante_id')->constrained('variantes')->restrictOnDelete();
            $table->date('fecha_operacion')
                ->comment('§7.5: el día de caja o el de la entrada, nunca created_at');

            $table->string('tipo', 20);
            $table->decimal('cantidad', 14, 3)->comment('Con signo: + entra, − sale');
            $table->decimal('costo_unitario', 14, 4)->comment('Por unidad BASE');
            $table->decimal('valor', 14, 2)->comment('Con signo, igual que la cantidad');

            $table->decimal('existencia_resultante', 14, 3);
            $table->decimal('valor_resultante', 14, 2);
            $table->decimal('costo_promedio_resultante', 14, 4);

            $table->boolean('sin_existencia')->default(false)
                ->comment('Salió más de lo que había: la tienda permite vender sin existencia');

            $table->nullableMorphs('referencia');
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->text('motivo')->nullable();

            // Append-only: no hay updated_at porque no hay updates.
            $table->timestamp('created_at')->nullable();

            $table->index(['tienda_id', 'variante_id', 'fecha_operacion']);
        });

        DB::statement("
            ALTER TABLE movimientos_inventario
            ADD CONSTRAINT movimientos_tipo_valido CHECK (
                tipo IN ('entrada', 'venta', 'anulacion_venta', 'anulacion_entrada', 'ajuste')
            ),
            ADD CONSTRAINT movimientos_cantidad_no_cero CHECK (cantidad <> 0),
            ADD CONSTRAINT movimientos_ajuste_con_motivo CHECK (tipo <> 'ajuste' OR motivo IS NOT NULL)
        ");

        /*
         * OR REPLACE no es adorno: `migrate:fresh` borra las TABLAS pero no
         * las funciones de Postgres. Sin él, el segundo migrate:fresh revienta
         * con "function already exists" — en local, en CI y en los tests.
         */
        DB::unprepared("
            CREATE OR REPLACE FUNCTION movimientos_inventario_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'El kardex es append-only: un movimiento no se edita ni se borra, se corrige con otro de signo contrario.';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER movimientos_inventario_append_only
            BEFORE UPDATE OR DELETE ON movimientos_inventario
            FOR EACH ROW EXECUTE FUNCTION movimientos_inventario_append_only();
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_inventario');
        DB::unprepared('DROP FUNCTION IF EXISTS movimientos_inventario_append_only()');
    }
};
