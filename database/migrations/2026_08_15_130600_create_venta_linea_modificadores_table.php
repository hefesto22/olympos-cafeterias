<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modificadores aplicados a una línea — SNAPSHOT (D5).
 *
 * "Latte 12 oz + leche de almendra + shot extra". El nombre y el cargo se
 * congelan: si mañana sube el precio del shot extra, el ticket de ayer sigue
 * diciendo lo que la clienta pagó.
 *
 * `precio_extra` INCLUYE ISV, igual que el precio de la variante. El
 * modificador NO tiene tasa propia: hereda la de la línea. Un shot extra sobre
 * un café al 15% va al 15%; sobre una cerveza al 18%, al 18%.
 *
 * `modificador_id` es nullOnDelete a propósito: si la dueña borra "Jarabe de
 * caramelo" del menú, el histórico tiene que seguir diciendo que esa venta lo
 * llevaba. El snapshot sobrevive al catálogo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('venta_linea_modificadores', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('venta_linea_id')->constrained('venta_lineas')->cascadeOnDelete();
            $table->foreignId('modificador_id')->nullable()
                ->constrained('modificadores')->nullOnDelete();

            $table->string('nombre')
                ->comment('Snapshot: sobrevive aunque el modificador se borre del menú');
            $table->decimal('precio_extra', 14, 2)->default(0)
                ->comment('CON ISV incluido. 0 = opción sin cargo, como "sin azúcar"');

            $table->timestamps();

            $table->index('venta_linea_id');
        });

        DB::statement('
            ALTER TABLE venta_linea_modificadores
            ADD CONSTRAINT venta_linea_mod_precio_no_negativo CHECK (precio_extra >= 0)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('venta_linea_modificadores');
    }
};
