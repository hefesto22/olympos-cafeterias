<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dos ajustes por tienda que pidió la abarrotería (13-oct-2026).
 *
 * ── modo_venta ───────────────────────────────────────────────────────────
 * `menu` = cuadrícula de tarjetas (la cafetería, 40 productos).
 * `escaner` = el input de código manda (la abarrotería, miles de empacados).
 * No es un rubro (§1.1): una perfumería también cobra escaneando. Default
 * `menu` para que la cafetería ya instalada quede exactamente como estaba.
 *
 * ── factura_a_pedido ─────────────────────────────────────────────────────
 * Con el CAI encendido, hoy TODA venta sale como factura. Mauricio, para la
 * abarrotería: "factura con CAI o solo recibo". Encendido, la cajera elige en
 * cada cobro; apagado, todo sigue saliendo como factura. Default `false`: la
 * cafetería no cambia.
 *
 * Emitir recibo teniendo CAI depende del régimen fiscal del negocio: el
 * toggle existe, pero encenderlo es decisión de la dueña con su contador.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->string('modo_venta', 10)->default('menu')->after('ancho_ticket')
                ->comment('menu = tarjetas para tocar · escaner = se cobra escaneando');
            $table->boolean('factura_a_pedido')->default(false)->after('cai_activo')
                ->comment('Con CAI: true = la cajera elige factura o recibo en cada venta; false = toda venta es factura');
        });

        DB::statement("
            ALTER TABLE tiendas
            ADD CONSTRAINT tiendas_modo_venta_valido
            CHECK (modo_venta IN ('menu', 'escaner'))
        ");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE tiendas DROP CONSTRAINT IF EXISTS tiendas_modo_venta_valido');

        Schema::table('tiendas', function (Blueprint $table): void {
            $table->dropColumn(['modo_venta', 'factura_a_pedido']);
        });
    }
};
