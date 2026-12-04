<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Venta a granel por peso (13-oct-2026).
 *
 * La abarrotería vende frijol, arroz y queso por libra: 1.5 lb es una venta
 * normal. `venta_lineas.cantidad` ya es NUMERIC(14,3) desde la primera
 * migración, así que el dato aguanta; lo que faltaba era saber QUÉ productos
 * aceptan decimales. Eso es de la unidad de medida, no del producto ni del
 * rubro: una libra se parte, una unidad no.
 *
 * Sin balanza conectada: la cajera digita el peso. La balanza integrada sigue
 * siendo alcance nuevo (§1.3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unidades', function (Blueprint $table): void {
            $table->boolean('permite_fraccion')->default(false)->after('abreviatura')
                ->comment('true = se vende con decimales (libra, kilo). false = solo enteros');
        });
    }

    public function down(): void
    {
        Schema::table('unidades', function (Blueprint $table): void {
            $table->dropColumn('permite_fraccion');
        });
    }
};
