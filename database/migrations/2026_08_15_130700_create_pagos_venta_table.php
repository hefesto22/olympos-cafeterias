<?php

declare(strict_types=1);

use App\Enums\FormaPago;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pagos de una venta (§8.4).
 *
 * PAGO MIXTO DESDE EL DÍA UNO: parte tarjeta, parte efectivo. Es lo normal en
 * tienda, y por eso los pagos son una tabla y no una columna de `ventas`.
 *
 * `SUM(pagos) >= total`, con vuelto solo sobre efectivo. La validación vive en
 * el Service porque cruza filas; el CHECK de acá solo garantiza que ningún
 * pago suelto sea cero o negativo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pagos_venta', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('venta_id')->constrained('ventas')->cascadeOnDelete();

            $table->string('forma_pago', 16);
            $table->decimal('monto', 14, 2);
            $table->string('referencia', 64)->nullable()
                ->comment('Últimos 4 de la tarjeta, número de transferencia. NUNCA el número completo (§13)');

            $table->timestamps();

            $table->index('venta_id');
        });

        $formas = implode("', '", FormaPago::valores());

        DB::statement("
            ALTER TABLE pagos_venta
            ADD CONSTRAINT pagos_venta_forma_valida CHECK (forma_pago IN ('{$formas}')),
            ADD CONSTRAINT pagos_venta_monto_positivo CHECK (monto > 0)
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_venta');
    }
};
