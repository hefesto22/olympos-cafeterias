<?php

declare(strict_types=1);

use App\Domain\ValueObjects\RTN;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A nombre de quién se emitió, congelado en la venta (§8.4 · §8.5).
 *
 * ── Por qué se copian el nombre y el RTN ─────────────────────────────────
 * Es exactamente el mismo motivo que el snapshot del CAI. Una empresa cambia
 * de razón social; si el ticket leyera `venta->cliente->nombre`, la
 * reimpresión de una factura de marzo saldría con el nombre nuevo sobre un
 * número viejo: un documento que nunca existió.
 *
 * `cliente_id` se conserva para poder buscar "todo lo que le vendí a este
 * cliente", pero NUNCA para armar el papel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table): void {
            $table->foreignId('cliente_id')->nullable()->after('cajero_id')
                ->constrained('clientes')->nullOnDelete();

            $table->string('cliente_nombre')->nullable()->after('cliente_id')
                ->comment('Snapshot: a nombre de quién se emitió, no quién es hoy');
            $table->string('cliente_rtn', RTN::LONGITUD)->nullable()->after('cliente_nombre');
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('cliente_id');
            $table->dropColumn(['cliente_nombre', 'cliente_rtn']);
        });
    }
};
