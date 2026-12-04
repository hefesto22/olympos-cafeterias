<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Existencia MATERIALIZADA por tienda y variante (§8.3 #5).
 *
 * La verdad es el kardex (`movimientos_inventario`); esta tabla es la suma ya
 * hecha, para que la caja no recorra 500k movimientos en cada venta. Se
 * actualiza en la MISMA transacción que el movimiento, siempre por
 * KardexService, y hay un test que la recalcula desde cero y compara exacto.
 *
 * Solo existe fila para la variante que LLEVA existencia: la base. El fardo
 * no tiene fila propia; descuenta de la Coca suelta.
 *
 * ── Valor y costo promedio (§8.3 #7) ─────────────────────────────────────
 * `valor` es la autoridad: el costo de lo que hay en el estante. El promedio
 * se recalcula en cada entrada como valor / cantidad, con 4 decimales. Al
 * agotarse, la última salida se lleva el residuo y el valor queda en 0.00
 * exacto (golden §9.C9.2).
 *
 * ── Vender sin existencia (§8.3 #6 · 13-oct-2026) ────────────────────────
 * La abarrotería eligió "deja vender y avisa": mientras se cargan las
 * entradas, el sistema va a decir 0 de cosas que están en el estante. La
 * cantidad puede quedar negativa SOLO si la fila queda marcada para revisar:
 * el CHECK lo impone la base, no la buena voluntad del código.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('existencias', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->foreignId('variante_id')->constrained('variantes')->restrictOnDelete();

            $table->decimal('cantidad', 14, 3)->default(0);
            $table->decimal('costo_promedio', 14, 4)->default(0)
                ->comment('§8.3 #7: valor / cantidad, recalculado en cada entrada');
            $table->decimal('valor', 14, 2)->default(0)
                ->comment('Costo de lo que hay. Al agotarse queda en 0.00 exacto');

            $table->boolean('revisar')->default(false)
                ->comment('Se vendió sin existencia: hay que contar o registrar la entrada que falta');

            $table->timestamps();

            $table->unique(['tienda_id', 'variante_id']);
            $table->index('variante_id');
        });

        DB::statement('
            ALTER TABLE existencias
            ADD CONSTRAINT existencias_negativa_solo_marcada CHECK (cantidad >= 0 OR revisar),
            ADD CONSTRAINT existencias_costo_no_negativo CHECK (costo_promedio >= 0)
        ');

        // Lo que la dueña abre cada mañana: lo que hay que revisar.
        DB::statement('CREATE INDEX existencias_por_revisar ON existencias (tienda_id) WHERE revisar');
    }

    public function down(): void
    {
        Schema::dropIfExists('existencias');
    }
};
