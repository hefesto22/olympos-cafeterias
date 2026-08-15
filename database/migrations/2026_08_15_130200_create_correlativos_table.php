<?php

declare(strict_types=1);

use App\Enums\TipoCorrelativo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Correlativos por tienda y tipo (§8.3 #10).
 *
 * ── Por qué una tabla y no MAX(numero)+1 ─────────────────────────────────
 * Dos cajeras cobrando en el mismo segundo con `MAX(numero)+1` generan el
 * MISMO número de ticket. El correlativo se toma con `SELECT … FOR UPDATE`
 * dentro de la transacción de la venta: la segunda transacción espera a que
 * la primera termine, y sale con el número siguiente.
 *
 * Hoy la cafetería cobra desde una sola PC (§8.7 #8), así que la colisión es
 * improbable — pero el producto se instala en tiendas con varias sucursales y
 * el correlativo es por tienda. Se hace bien desde el día uno porque un número
 * duplicado en un documento fiscal no se arregla después.
 *
 * Un número consumido NUNCA se reutiliza, ni aunque el documento se anule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('correlativos', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->cascadeOnDelete();

            $table->string('tipo', 20)
                ->comment('ticket | cai | compra | ajuste | traslado');
            $table->string('prefijo', 12)->nullable()
                ->comment('Se antepone al número. Ej: CENTRO-000123');
            $table->unsignedBigInteger('ultimo_numero')->default(0)
                ->comment('Último número ENTREGADO. El siguiente es este + 1');
            $table->unsignedSmallInteger('relleno')->default(6)
                ->comment('Dígitos con ceros a la izquierda: 6 → 000123');

            $table->timestamps();

            $table->unique(['tienda_id', 'tipo']);
        });

        $tipos = implode("', '", TipoCorrelativo::valores());

        DB::statement("
            ALTER TABLE correlativos
            ADD CONSTRAINT correlativos_tipo_valido CHECK (tipo IN ('{$tipos}'))
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('correlativos');
    }
};
