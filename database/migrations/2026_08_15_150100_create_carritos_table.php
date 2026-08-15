<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El carrito en curso, atado a la sesión de caja (§8.4).
 *
 * ── El problema que resuelve ─────────────────────────────────────────────
 * "Si se cae el internet o la cajera recarga, el carrito se recupera. Sin eso,
 * una desconexión con 15 productos escaneados es una clienta furiosa."
 *
 * ── Por qué una tabla propia y no una venta en estado borrador ───────────
 * §8.4 lo había pensado como un `Venta` en estado `borrador`. Al construirlo
 * aparecieron dos razones para no hacerlo:
 *
 *  1. `venta_linea_modificadores` NO guarda a qué grupo pertenece cada extra
 *     —no lo necesita, porque el ticket solo imprime nombre y cargo—. Pero el
 *     modal de la pantalla SÍ lo necesita para volver a marcar las opciones.
 *     Recuperar desde ahí obligaba a agregarle una columna a una tabla que es
 *     parte del registro fiscal, para uso exclusivo de la pantalla.
 *  2. `ventas` es append-only (§8.4): no se edita ni se borra. Un carrito se
 *     reescribe con cada toque y se tira al cobrar. Meter filas descartables
 *     en la tabla que se audita contradice la regla que la protege.
 *
 * El carrito es estado de pantalla, no un documento. Una fila por turno, un
 * UPDATE por toque, y se borra sola cuando la venta se cobra.
 *
 * ── jsonb y no columnas ──────────────────────────────────────────────────
 * Lo que se guarda es exactamente el arreglo que la pantalla ya maneja. Darle
 * columnas obligaría a mantener dos formas de lo mismo sincronizadas, y este
 * dato no se consulta ni se reporta: se escribe entero y se lee entero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carritos', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('caja_sesion_id')->constrained('caja_sesiones')->cascadeOnDelete();
            $table->foreignId('actualizado_por')->nullable()->constrained('users')->nullOnDelete();

            $table->jsonb('lineas');

            $table->timestamps();
        });

        /*
         * El único va APARTE y no encadenado a constrained(): esa devuelve un
         * ForeignKeyDefinition, que extiende Fluent y se traga en silencio
         * cualquier método que no conozca (§9.H #4). La migración correría
         * DONE y el índice no existiría.
         */
        Schema::table('carritos', function (Blueprint $table): void {
            $table->unique('caja_sesion_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carritos');
    }
};
