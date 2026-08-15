<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * LA VARIANTE ES LA UNIDAD REAL DE NEGOCIO (§8.2).
 *
 * Precio, costo, tasa de impuesto y código de barras viven AQUÍ, nunca en
 * `productos`. Un producto sin atributos que generen variante produce una
 * variante única implícita: así una dona sin tamaños se maneja igual que un
 * latte con tres, sin bifurcar el código.
 *
 * ── precio_venta INCLUYE ISV (§8.3 #2) ───────────────────────────────────
 * En el retail hondureño la etiqueta dice lo que la clienta paga. El desglose
 * se calcula HACIA ATRÁS al emitir: base = total / (1 + tasa), isv = total − base.
 * Nunca al revés: sumar isv = base × tasa desvía el total un centavo.
 *
 * ── costo: digitado, no calculado (C2, 15-ago-2026) ──────────────────────
 * Mauricio: "no lo compliques tanto, si tiene variantes se crearán con sus
 * respectivos costos". El usuario escribe el costo junto al precio y el
 * Service lo congela en venta_lineas.costo_unitario al cobrar.
 *
 * Es LA MISMA COLUMNA que usará el promedio ponderado de §8.3 #7 el día que
 * un cliente sí controle existencia: ahí la recalcula el motor de costeo como
 * valor_inventario / existencia. Una sola columna, sin migrar datos después.
 *
 * ── controla_existencia (C1, 15-ago-2026) ────────────────────────────────
 * Mauricio: "no tendrá entradas, solo es para saber qué es lo que se vende;
 * no tendrá cantidades en existencia". Un latte no se compra en lote y nadie
 * va a registrar entradas cada mañana.
 *
 * Con la bandera en FALSE el Service NO genera movimiento de kardex, NO valida
 * el CHECK de existencia negativa y NO toca inventario: la venta simplemente
 * se registra. La columna existe desde la primera migración porque el motor es
 * universal — la perfumería la va a encender — y agregarla después obligaría a
 * tocar ventas con dinero de por medio.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variantes', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('producto_id')
                ->constrained('productos')->cascadeOnDelete();

            $table->string('sku')->unique()
                ->comment('Único GLOBAL, no por producto');
            $table->string('nombre_variante')->nullable()
                ->comment('Derivado y desnormalizado para la pantalla de venta: "12 oz · Caliente". Evita un JOIN en el camino caliente');

            /*
             * Postgres no sabe imponer "esta COMBINACIÓN de filas del pivote es
             * única". Se resuelve con esta columna derivada: los ids de
             * atributo_valores ordenados y unidos con guion ("3-7"), más un
             * único compuesto con producto_id.
             *
             * Sin esto se cuela un latte de 12 oz duplicado y la cajera ve dos
             * botones idénticos en la pantalla de venta.
             *
             * Cadena vacía = variante única implícita (producto sin atributos
             * que generen variante).
             */
            $table->string('clave_atributos', 255)->default('')
                ->comment('IDs de atributo_valores ordenados y unidos con guion. Vacío = variante única implícita');

            $table->decimal('precio_venta', 14, 2)
                ->comment('§8.3 #2: PRECIO FINAL CON ISV INCLUIDO. El desglose se calcula hacia atrás');
            $table->decimal('costo', 14, 4)->default(0)
                ->comment('C2: digitado a mano mientras controla_existencia = false. Cuando se encienda, lo recalcula el promedio ponderado de §8.3 #7');
            $table->decimal('tasa_isv', 5, 4)->default(0.1500)
                ->comment('§8.3 #2: default general 15%. 18% para alcohol y tabaco, 0 para exentos. Vive por variante, nunca como enum');

            $table->boolean('controla_existencia')->default(false)
                ->comment('C1: false = no genera kardex ni valida existencia. La cafetería lo deja en false para todo el menú');

            $table->boolean('activo')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            $table->unique(['producto_id', 'clave_atributos'], 'variantes_combinacion_unica');
            $table->index(['activo', 'producto_id']);
        });

        DB::statement('
            ALTER TABLE variantes
            ADD CONSTRAINT variantes_precio_no_negativo CHECK (precio_venta >= 0),
            ADD CONSTRAINT variantes_costo_no_negativo  CHECK (costo >= 0),
            ADD CONSTRAINT variantes_tasa_isv_valida    CHECK (tasa_isv >= 0 AND tasa_isv <= 1)
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('variantes');
    }
};
