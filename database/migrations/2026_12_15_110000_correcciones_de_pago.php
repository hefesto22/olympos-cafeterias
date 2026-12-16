<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| CORREGIR CÓMO SE COBRÓ UNA VENTA (15-dic-2026)
|--------------------------------------------------------------------------
| "En ventas del día que pueda modificar cómo se cobró, en caso de que se
| equivoque: puso efectivo pero era a crédito." Lo corrige la cajera, con su
| turno ABIERTO (respuesta de Mauricio): así el corte sale bien y no cambia
| un arqueo que ya se contó.
|
| Los pagos de la venta se reemplazan; lo que había y lo que quedó se guarda
| acá, append-only, con quién, cuándo y el motivo. Si cambia lo fiado, la
| cuenta del cliente lo registra con un movimiento `correccion_pago`.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correcciones_pago', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('venta_id')->constrained('ventas')->restrictOnDelete();
            $table->foreignId('caja_sesion_id')->constrained('caja_sesiones')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->jsonb('antes')->comment('Los pagos como estaban: forma, monto, referencia');
            $table->jsonb('despues')->comment('Los pagos como quedaron');
            $table->text('motivo');
            $table->timestamp('created_at');

            $table->index('venta_id');
            $table->index('caja_sesion_id');
        });

        DB::statement('ALTER TABLE correcciones_pago ADD CONSTRAINT correcciones_pago_con_motivo CHECK (length(btrim(motivo)) > 0)');

        DB::unprepared("
            CREATE OR REPLACE FUNCTION correcciones_pago_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'Las correcciones de pago son append-only: no se editan ni se borran.';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER correcciones_pago_append_only
            BEFORE UPDATE OR DELETE ON correcciones_pago
            FOR EACH ROW EXECUTE FUNCTION correcciones_pago_append_only();
        ");

        // ── La cuenta del cliente conoce la corrección, en los dos sentidos ──
        DB::statement('ALTER TABLE movimientos_credito DROP CONSTRAINT movimientos_credito_tipo_valido');
        DB::statement('ALTER TABLE movimientos_credito DROP CONSTRAINT movimientos_credito_signo');
        DB::statement("
            ALTER TABLE movimientos_credito
            ADD CONSTRAINT movimientos_credito_tipo_valido CHECK (
                tipo IN ('cargo', 'abono', 'anulacion_venta', 'devolucion', 'anulacion_abono', 'correccion_pago')
            ),
            ADD CONSTRAINT movimientos_credito_signo CHECK (
                (tipo IN ('cargo', 'anulacion_abono') AND monto > 0)
                OR (tipo IN ('abono', 'anulacion_venta', 'devolucion') AND monto < 0)
                OR tipo = 'correccion_pago'
            )
        ");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE movimientos_credito DROP CONSTRAINT movimientos_credito_signo');
        DB::statement('ALTER TABLE movimientos_credito DROP CONSTRAINT movimientos_credito_tipo_valido');
        DB::statement("
            ALTER TABLE movimientos_credito
            ADD CONSTRAINT movimientos_credito_tipo_valido CHECK (
                tipo IN ('cargo', 'abono', 'anulacion_venta', 'devolucion', 'anulacion_abono')
            ),
            ADD CONSTRAINT movimientos_credito_signo CHECK (
                (tipo IN ('cargo', 'anulacion_abono') AND monto > 0)
                OR (tipo IN ('abono', 'anulacion_venta', 'devolucion') AND monto < 0)
            )
        ");

        DB::unprepared('DROP TRIGGER IF EXISTS correcciones_pago_append_only ON correcciones_pago');
        DB::unprepared('DROP FUNCTION IF EXISTS correcciones_pago_append_only()');
        Schema::dropIfExists('correcciones_pago');
    }
};
