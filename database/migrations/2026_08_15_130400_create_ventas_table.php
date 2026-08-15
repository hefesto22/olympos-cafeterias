<?php

declare(strict_types=1);

use App\Enums\EstadoVenta;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ventas (§8.4).
 *
 * ── borrador → cobrada → (anulada) ───────────────────────────────────────
 * El carrito en curso se persiste como BORRADOR en el servidor, atado a la
 * sesión de caja: si se cae el internet o la cajera recarga, se recupera. Sin
 * eso, una desconexión con 15 productos escaneados es una clienta furiosa.
 *
 * `cobrada` es APPEND-ONLY: no se edita ni se borra. Se anula con motivo y
 * usuario, y queda en bitácora. Una venta anulada NO libera su correlativo.
 *
 * ── Idempotencia (§8.3 #4) ───────────────────────────────────────────────
 * `idempotency_key` con único: el doble clic de la cajera no puede crear dos
 * ventas ni descontar dos veces. Deshabilitar el botón al enviar es el
 * cinturón; esta restricción es el arnés. La de PHP pierde la carrera cuando
 * llegan dos requests al mismo milisegundo; la de la base no.
 *
 * ── Sin cliente_id todavía ───────────────────────────────────────────────
 * §8.4 lo contempla nullable, pero no existe tabla `clientes` y la mayoría de
 * ventas de cafetería son a público general. Se agrega cuando se construya el
 * módulo, junto al código que lo lee — no antes (§L4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ventas', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->foreignId('caja_sesion_id')->constrained('caja_sesiones')->restrictOnDelete();
            $table->foreignId('cajero_id')->constrained('users')->restrictOnDelete();

            $table->string('numero', 32)->nullable()
                ->comment('Correlativo formateado. Null mientras es borrador: el número se consume al cobrar');

            $table->date('fecha_operacion')
                ->comment('§7.5: la hereda de la sesión de caja. Los reportes filtran por acá, NUNCA por created_at');

            // §8.3 #1: NUMERIC, jamás float. §8.3 #2: el precio de lista ya
            // trae el ISV; base e isv se calculan HACIA ATRÁS al cobrar.
            $table->decimal('subtotal', 14, 2)->default(0)
                ->comment('Suma de líneas con ISV incluido, antes de descuento global');
            $table->decimal('descuento', 14, 2)->default(0);
            $table->decimal('base_imponible', 14, 2)->default(0);
            $table->decimal('isv', 14, 2)->default(0);
            $table->decimal('total', 14, 2)->default(0);

            $table->string('estado', 12)->default(EstadoVenta::Borrador->value);

            $table->string('idempotency_key', 64)->nullable()->unique()
                ->comment('§8.3 #4: se fija al cobrar. Único en la base, no solo en PHP');

            $table->timestampTz('cobrada_en')->nullable();
            $table->timestampTz('anulada_en')->nullable();
            $table->foreignId('anulada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('motivo_anulacion')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // El correlativo es único DENTRO de la tienda, no global.
            $table->unique(['tienda_id', 'numero']);
            $table->index(['tienda_id', 'fecha_operacion', 'estado']);
            $table->index(['caja_sesion_id', 'estado']);
        });

        $estados = implode("', '", EstadoVenta::valores());

        DB::statement("
            ALTER TABLE ventas
            ADD CONSTRAINT ventas_estado_valido CHECK (estado IN ('{$estados}')),
            ADD CONSTRAINT ventas_montos_no_negativos CHECK (
                subtotal >= 0 AND descuento >= 0 AND base_imponible >= 0
                AND isv >= 0 AND total >= 0
            ),
            ADD CONSTRAINT ventas_cobrada_tiene_numero CHECK (
                estado = 'borrador' OR numero IS NOT NULL
            ),
            ADD CONSTRAINT ventas_anulada_tiene_motivo CHECK (
                estado <> 'anulada' OR (anulada_en IS NOT NULL AND motivo_anulacion IS NOT NULL)
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('ventas');
    }
};
