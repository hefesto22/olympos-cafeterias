<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El número fiscal y su respaldo, congelados en la venta (§8.4 · §8.5).
 *
 * ── Por qué se copia el CAI y no se lee por la relación ──────────────────
 * Una factura se reimprime meses después, cuando el CAI ya venció y la tienda
 * está usando otro. Si el ticket leyera `venta->cai->codigo`, la reimpresión
 * saldría con el CAI NUEVO sobre un número de la serie VIEJA: un documento que
 * nunca existió. El código, el rango y la fecha límite se copian al cobrar y
 * no se vuelven a tocar.
 *
 * `cai_id` se conserva igual, pero solo para trazar y reportar — nunca para
 * armar el papel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table): void {
            $table->foreignId('cai_id')->nullable()->after('numero')
                ->constrained('cais')->restrictOnDelete();

            $table->string('numero_fiscal', 24)->nullable()->after('cai_id')
                ->comment('000-001-01-00000001. Null cuando la tienda opera sin CAI (§8.5)');

            $table->string('cai_codigo', 41)->nullable()->after('numero_fiscal')
                ->comment('Snapshot: el CAI vigente AL COBRAR, no el de hoy');
            $table->string('cai_rango_desde', 24)->nullable()->after('cai_codigo');
            $table->string('cai_rango_hasta', 24)->nullable()->after('cai_rango_desde');
            $table->date('cai_fecha_limite')->nullable()->after('cai_rango_hasta');

            /*
             * Único GLOBAL y no por tienda: el número fiscal ya lleva adentro
             * el establecimiento y el punto de emisión, así que dos tiendas
             * nunca pueden generar el mismo. Repetirlo ante el SAR es el error
             * que este índice hace imposible.
             */
            $table->unique('numero_fiscal');
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table): void {
            $table->dropUnique(['numero_fiscal']);
            $table->dropConstrainedForeignId('cai_id');
            $table->dropColumn([
                'numero_fiscal', 'cai_codigo', 'cai_rango_desde',
                'cai_rango_hasta', 'cai_fecha_limite',
            ]);
        });
    }
};
