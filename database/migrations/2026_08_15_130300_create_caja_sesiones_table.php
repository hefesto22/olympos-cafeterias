<?php

declare(strict_types=1);

use App\Enums\EstadoCajaSesion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sesiones de caja (§8.4).
 *
 * ── La caja se abre explícitamente con su fondo ──────────────────────────
 * Sin caja abierta no se puede cobrar. Abrir caja es parte del ritual del día
 * en un mostrador, no una fricción.
 *
 * ── El cierre es A CIEGAS ────────────────────────────────────────────────
 * La cajera digita `monto_contado` ANTES de ver el total del sistema. Un
 * cierre que muestra el esperado primero no detecta faltantes: la persona
 * ajusta lo que escribe a lo que ve. Esto es una decisión de producto, no un
 * detalle de pantalla.
 *
 * ── UNA sola sesión abierta por tienda (§8.7 #8, 15-ago-2026) ────────────
 * "Una caja que es la de la computadora." La restricción vive en la BASE con
 * un índice único parcial, no en un `if` de PHP: dos pestañas abiertas del
 * panel intentando abrir turno son dos requests concurrentes, y una validación
 * en PHP pierde esa carrera.
 *
 * ── fecha_operacion (§7.5) ───────────────────────────────────────────────
 * La fija la APERTURA, no el reloj. Si la cafetería cierra a la 1 am, las
 * ventas de la madrugada pertenecen al día que abrió la caja. Toda hora la
 * genera PHP: prohibido `now()` de Postgres, que en un VPS en UTC correría el
 * corte 6 horas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('caja_sesiones', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            // §9.H #4: comment() ANTES de constrained(). Después, la llamada cae
            // en el __call() de Fluent, se traga en silencio y el comentario
            // nunca llega a la base — la migración corre DONE igual.
            $table->foreignId('usuario_id')
                ->comment('Quién abrió el turno')
                ->constrained('users')->restrictOnDelete();

            $table->date('fecha_operacion')
                ->comment('§7.5: día de caja, lo fija la apertura. NUNCA se filtra por created_at');

            $table->timestampTz('abierta_en');
            $table->timestampTz('cerrada_en')->nullable();

            $table->decimal('monto_apertura', 14, 2)->default(0)
                ->comment('Fondo con el que arranca el turno');

            // Totales calculados al cerrar, uno por forma de pago.
            $table->decimal('total_efectivo', 14, 2)->default(0);
            $table->decimal('total_tarjeta', 14, 2)->default(0);
            $table->decimal('total_transferencia', 14, 2)->default(0);
            $table->decimal('total_otro', 14, 2)->default(0);

            $table->decimal('monto_contado', 14, 2)->nullable()
                ->comment('Lo que la cajera contó. Se digita ANTES de ver el esperado');
            $table->decimal('diferencia', 14, 2)->nullable()
                ->comment('contado − (apertura + efectivo). Negativo = faltante');

            $table->string('estado', 12)->default(EstadoCajaSesion::Abierta->value);

            $table->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notas_cierre')->nullable();

            $table->timestamps();

            $table->index(['tienda_id', 'fecha_operacion']);
            $table->index('estado');
        });

        $estados = implode("', '", EstadoCajaSesion::valores());

        DB::statement("
            ALTER TABLE caja_sesiones
            ADD CONSTRAINT caja_sesiones_estado_valido CHECK (estado IN ('{$estados}')),
            ADD CONSTRAINT caja_sesiones_apertura_no_negativa CHECK (monto_apertura >= 0),
            ADD CONSTRAINT caja_sesiones_cerrada_coherente CHECK (
                (estado = 'abierta'  AND cerrada_en IS NULL)
                OR
                (estado = 'cerrada' AND cerrada_en IS NOT NULL)
            )
        ");

        /*
         * LA REGLA DE §8.7 #8, HECHA RESTRICCIÓN.
         * Índice único parcial: como máximo UNA sesión abierta por tienda.
         * Postgres lo resuelve nativamente; es otra razón de la paridad de §7.1.
         */
        DB::statement("
            CREATE UNIQUE INDEX caja_sesiones_una_abierta_por_tienda
            ON caja_sesiones (tienda_id)
            WHERE estado = 'abierta'
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('caja_sesiones');
    }
};
