<?php

declare(strict_types=1);

use App\Enums\TipoCorrelativo;
use App\Models\Tienda;
use App\Services\Venta\SiguienteCorrelativoService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| VENTA AL CRÉDITO (FIADO) Y ABONOS (5-dic-2026)
|--------------------------------------------------------------------------
| Mauricio: "que en clientes esté crédito, cuando se le da fiado al cliente
| que tenga para abonos". Para fiar, sí o sí identidad o RTN y el nombre.
|
| · "Crédito" es una forma de pago más: puede ser toda la venta o una parte
|   (L 100 en efectivo y el resto fiado). No entra al arqueo.
| · El saldo de cada cliente es una cuenta corriente: cada cargo y cada abono
|   deja un movimiento append-only con el saldo que quedó, igual que el
|   kardex. `clientes.saldo_credito` es el saldo materializado y se actualiza
|   en la misma transacción, con la fila del cliente bloqueada.
| · Un abono en efectivo entra a la caja del turno (suma al arqueo); por
|   transferencia o depósito solo se registra.
| · La devolución de una venta fiada baja primero el saldo: ese dinero nunca
|   entró a la caja y no puede salir de ella.
*/
return new class extends Migration
{
    public function up(): void
    {
        // ── Clientes: identidad y saldo ──────────────────────────────────
        Schema::table('clientes', function (Blueprint $table): void {
            $table->string('dni', 13)->nullable()->after('rtn')
                ->comment('Identidad, 13 dígitos sin guiones. Para fiar: identidad o RTN');
            $table->decimal('saldo_credito', 14, 2)->default(0)
                ->comment('Lo que debe. Materializado: la verdad es la suma de movimientos_credito');
        });

        DB::statement('CREATE UNIQUE INDEX clientes_dni_unico ON clientes (dni) WHERE dni IS NOT NULL');
        DB::statement("ALTER TABLE clientes ADD CONSTRAINT clientes_dni_formato CHECK (dni IS NULL OR dni ~ '^[0-9]{13}$')");

        // ── Crédito como forma de pago ────────────────────────────────────
        DB::statement('ALTER TABLE pagos_venta DROP CONSTRAINT IF EXISTS pagos_venta_forma_valida');
        DB::statement("ALTER TABLE pagos_venta ADD CONSTRAINT pagos_venta_forma_valida
            CHECK (forma_pago IN ('efectivo', 'tarjeta', 'sin_contacto', 'transferencia', 'credito', 'otro'))");

        // ── El turno sabe cuánto se fió y cuánto se abonó ─────────────────
        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->decimal('total_credito', 14, 2)->default(0)
                ->comment('Vendido al crédito en el turno. No es efectivo');
            $table->decimal('total_abonos_efectivo', 14, 2)->default(0)
                ->comment('Abonos en efectivo: entran al arqueo');
            $table->decimal('total_abonos_otros', 14, 2)->default(0)
                ->comment('Abonos por transferencia o depósito: no entran al arqueo');
        });

        // ── La devolución de lo fiado baja el saldo, no saca efectivo ─────
        Schema::table('devoluciones', function (Blueprint $table): void {
            $table->decimal('a_credito', 14, 2)->default(0)
                ->comment('Parte de la devolución que bajó el saldo del cliente. El resto salió en efectivo');
        });
        DB::statement('ALTER TABLE devoluciones ADD CONSTRAINT devoluciones_a_credito_valido CHECK (a_credito >= 0 AND a_credito <= total)');

        // ── Correlativo de abonos ─────────────────────────────────────────
        $tipos = implode("', '", TipoCorrelativo::valores());
        DB::statement('ALTER TABLE correlativos DROP CONSTRAINT correlativos_tipo_valido');
        DB::statement("ALTER TABLE correlativos ADD CONSTRAINT correlativos_tipo_valido CHECK (tipo IN ('{$tipos}'))");

        // ── Abonos ────────────────────────────────────────────────────────
        Schema::create('abonos_credito', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->foreignId('caja_sesion_id')->nullable()
                ->comment('El turno donde entró. Obligatorio en efectivo; en transferencia, el turno abierto si había')
                ->constrained('caja_sesiones')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('numero', 30);
            $table->date('fecha_operacion');
            $table->string('forma_pago', 16);
            $table->decimal('monto', 14, 2);
            $table->string('referencia', 64)->nullable()
                ->comment('Número de transferencia o de boleta de depósito');
            $table->decimal('saldo_anterior', 14, 2);
            $table->decimal('saldo_despues', 14, 2);
            $table->timestamp('anulado_en')->nullable();
            $table->foreignId('anulado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('motivo_anulacion')->nullable();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();

            $table->unique(['tienda_id', 'numero']);
            $table->index('cliente_id');
            $table->index('caja_sesion_id');
            $table->index(['tienda_id', 'fecha_operacion']);
        });

        DB::statement("
            ALTER TABLE abonos_credito
            ADD CONSTRAINT abonos_credito_forma_valida CHECK (forma_pago IN ('efectivo', 'transferencia', 'deposito')),
            ADD CONSTRAINT abonos_credito_monto_positivo CHECK (monto > 0),
            ADD CONSTRAINT abonos_credito_efectivo_con_turno CHECK (forma_pago <> 'efectivo' OR caja_sesion_id IS NOT NULL),
            ADD CONSTRAINT abonos_credito_anulacion_completa CHECK (
                (anulado_en IS NULL AND anulado_por IS NULL)
                OR (anulado_en IS NOT NULL AND anulado_por IS NOT NULL AND length(btrim(coalesce(motivo_anulacion, ''))) > 0)
            )
        ");

        // ── La cuenta corriente: append-only, como el kardex ──────────────
        Schema::create('movimientos_credito', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->string('tipo', 20);
            $table->decimal('monto', 14, 2)
                ->comment('Con signo: + sube lo que debe (cargo), − lo baja (abono, anulación, devolución)');
            $table->decimal('saldo_resultante', 14, 2);
            $table->date('fecha_operacion');
            $table->foreignId('venta_id')->nullable()->constrained('ventas')->restrictOnDelete();
            $table->foreignId('abono_id')->nullable()->constrained('abonos_credito')->restrictOnDelete();
            $table->foreignId('devolucion_id')->nullable()->constrained('devoluciones')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('descripcion');
            $table->timestamp('created_at');

            $table->index(['cliente_id', 'id']);
            $table->index('venta_id');
            $table->index('abono_id');
        });

        DB::statement("
            ALTER TABLE movimientos_credito
            ADD CONSTRAINT movimientos_credito_tipo_valido CHECK (
                tipo IN ('cargo', 'abono', 'anulacion_venta', 'devolucion', 'anulacion_abono')
            ),
            ADD CONSTRAINT movimientos_credito_monto_no_cero CHECK (monto <> 0),
            ADD CONSTRAINT movimientos_credito_signo CHECK (
                (tipo IN ('cargo', 'anulacion_abono') AND monto > 0)
                OR (tipo IN ('abono', 'anulacion_venta', 'devolucion') AND monto < 0)
            )
        ");

        DB::unprepared("
            CREATE OR REPLACE FUNCTION movimientos_credito_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'La cuenta de crédito es append-only: un movimiento no se edita ni se borra, se corrige con otro de signo contrario.';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER movimientos_credito_append_only
            BEFORE UPDATE OR DELETE ON movimientos_credito
            FOR EACH ROW EXECUTE FUNCTION movimientos_credito_append_only();
        ");

        // Las tiendas que ya existen necesitan su correlativo de abonos.
        foreach (Tienda::query()->get() as $tienda) {
            app(SiguienteCorrelativoService::class)->configurarTodos($tienda);
        }
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS movimientos_credito_append_only ON movimientos_credito');
        DB::unprepared('DROP FUNCTION IF EXISTS movimientos_credito_append_only()');
        Schema::dropIfExists('movimientos_credito');
        Schema::dropIfExists('abonos_credito');

        DB::table('correlativos')->where('tipo', 'abono')->delete();
        DB::statement('ALTER TABLE correlativos DROP CONSTRAINT correlativos_tipo_valido');
        DB::statement("ALTER TABLE correlativos ADD CONSTRAINT correlativos_tipo_valido CHECK (tipo IN ('ticket', 'cai', 'compra', 'ajuste', 'traslado', 'devolucion'))");

        DB::statement('ALTER TABLE devoluciones DROP CONSTRAINT IF EXISTS devoluciones_a_credito_valido');
        Schema::table('devoluciones', function (Blueprint $table): void {
            $table->dropColumn('a_credito');
        });

        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->dropColumn(['total_credito', 'total_abonos_efectivo', 'total_abonos_otros']);
        });

        DB::statement('ALTER TABLE pagos_venta DROP CONSTRAINT IF EXISTS pagos_venta_forma_valida');
        DB::statement("ALTER TABLE pagos_venta ADD CONSTRAINT pagos_venta_forma_valida
            CHECK (forma_pago IN ('efectivo', 'tarjeta', 'sin_contacto', 'transferencia', 'otro'))");

        DB::statement('ALTER TABLE clientes DROP CONSTRAINT IF EXISTS clientes_dni_formato');
        DB::statement('DROP INDEX IF EXISTS clientes_dni_unico');
        Schema::table('clientes', function (Blueprint $table): void {
            $table->dropColumn(['dni', 'saldo_credito']);
        });
    }
};
