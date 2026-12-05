<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| PAGO SIN CONTACTO E IDENTIDAD DEL CLIENTE (5-dic-2026)
|--------------------------------------------------------------------------
| · "Sin contacto" es una forma de pago propia: se suma en el corte aparte de
|   la tarjeta, y como la tarjeta, no entra al arqueo de efectivo.
| · Una factura de más de L 10,000 lleva RTN o identidad. La identidad se
|   COPIA a la venta, igual que el nombre y el RTN (§8.5): 13 dígitos sin
|   guiones.
*/
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE pagos_venta DROP CONSTRAINT IF EXISTS pagos_venta_forma_valida');
        DB::statement("ALTER TABLE pagos_venta ADD CONSTRAINT pagos_venta_forma_valida
            CHECK (forma_pago IN ('efectivo', 'tarjeta', 'sin_contacto', 'transferencia', 'otro'))");

        Schema::table('caja_sesiones', function (Blueprint $table): void {
            // Lo cobrado sin contacto en el turno. No es efectivo.
            $table->decimal('total_sin_contacto', 14, 2)->default(0)->after('total_tarjeta');
        });

        Schema::table('ventas', function (Blueprint $table): void {
            // Identidad (DNI) de quien compra cuando no tiene RTN.
            $table->string('cliente_dni', 13)->nullable()->after('cliente_rtn');
        });

        DB::statement("ALTER TABLE ventas ADD CONSTRAINT ventas_cliente_dni_formato
            CHECK (cliente_dni IS NULL OR cliente_dni ~ '^[0-9]{13}$')");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE ventas DROP CONSTRAINT IF EXISTS ventas_cliente_dni_formato');

        Schema::table('ventas', function (Blueprint $table): void {
            $table->dropColumn('cliente_dni');
        });

        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->dropColumn('total_sin_contacto');
        });

        DB::statement('ALTER TABLE pagos_venta DROP CONSTRAINT IF EXISTS pagos_venta_forma_valida');
        DB::statement("ALTER TABLE pagos_venta ADD CONSTRAINT pagos_venta_forma_valida
            CHECK (forma_pago IN ('efectivo', 'tarjeta', 'transferencia', 'otro'))");
    }
};
