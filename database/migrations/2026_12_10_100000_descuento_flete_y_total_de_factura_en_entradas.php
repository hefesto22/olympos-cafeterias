<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Descuento, flete y total de la factura en las entradas (10-dic-2026).
 *
 * Mauricio, con las dos primeras facturas del súper en la mano: el
 * descuento por línea, el flete repartido en el costo y el total de la
 * factura para ver si cuadra con lo cargado.
 *
 * Solo AGREGA columnas: las entradas viejas quedan como estaban. En ellas
 * `costo_factura` e `importe` quedan vacíos y valen `costo_unitario` y
 * `subtotal`, que es lo que se escribió entonces.
 *
 * ── Qué guarda cada línea ────────────────────────────────────────────────
 *   costo_factura  el c/u como viene en la factura (con ISV si es gravado)
 *   descuento      el de la línea, en lempiras, como viene en la factura
 *   importe        cantidad × costo_factura − descuento: lo que se pagó
 *   flete          la parte del flete que le tocó, según su importe
 *   tasa_isv       la que se le quitó al costo; null si se escribió sin ISV
 *   costo_unitario el que entra al kardex: (importe + flete) ÷ (1 + tasa)
 *   subtotal       cantidad × costo_unitario: lo que vale en el inventario
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entradas', function (Blueprint $table): void {
            $table->decimal('flete', 14, 2)->default(0)
                ->comment('Flete de la factura, repartido en el costo de cada línea según su importe');
            $table->decimal('total_factura', 14, 2)->nullable()
                ->comment('El total que dice la factura del proveedor; null si no se escribió');
        });

        Schema::table('entrada_lineas', function (Blueprint $table): void {
            $table->decimal('costo_factura', 14, 4)->nullable()
                ->comment('El costo de cada uno como viene en la factura, antes del descuento');
            $table->decimal('descuento', 14, 2)->default(0)
                ->comment('Descuento de la línea, en lempiras');
            $table->decimal('importe', 14, 2)->nullable()
                ->comment('cantidad × costo_factura − descuento: lo que se pagó por la línea');
            $table->decimal('flete', 14, 2)->default(0)
                ->comment('La parte del flete de la entrada que le tocó a esta línea');
            $table->decimal('tasa_isv', 5, 4)->nullable()
                ->comment('La tasa que se le quitó al costo; null si el costo se escribió sin ISV');
        });

        DB::statement('
            ALTER TABLE entradas
            ADD CONSTRAINT entradas_flete_no_negativo CHECK (flete >= 0),
            ADD CONSTRAINT entradas_total_factura_no_negativo CHECK (total_factura IS NULL OR total_factura >= 0)
        ');

        DB::statement('
            ALTER TABLE entrada_lineas
            ADD CONSTRAINT entrada_lineas_descuento_no_negativo CHECK (descuento >= 0),
            ADD CONSTRAINT entrada_lineas_flete_no_negativo CHECK (flete >= 0),
            ADD CONSTRAINT entrada_lineas_importe_no_negativo CHECK (importe IS NULL OR importe >= 0)
        ');
    }

    public function down(): void
    {
        DB::statement('
            ALTER TABLE entrada_lineas
            DROP CONSTRAINT IF EXISTS entrada_lineas_descuento_no_negativo,
            DROP CONSTRAINT IF EXISTS entrada_lineas_flete_no_negativo,
            DROP CONSTRAINT IF EXISTS entrada_lineas_importe_no_negativo
        ');

        DB::statement('
            ALTER TABLE entradas
            DROP CONSTRAINT IF EXISTS entradas_flete_no_negativo,
            DROP CONSTRAINT IF EXISTS entradas_total_factura_no_negativo
        ');

        Schema::table('entrada_lineas', function (Blueprint $table): void {
            $table->dropColumn(['costo_factura', 'descuento', 'importe', 'flete', 'tasa_isv']);
        });

        Schema::table('entradas', function (Blueprint $table): void {
            $table->dropColumn(['flete', 'total_factura']);
        });
    }
};
