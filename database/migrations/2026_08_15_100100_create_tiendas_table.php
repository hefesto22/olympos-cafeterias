<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sucursales de la instalación (ADR-0002).
 *
 * El sistema es SINGLE-TENANT: una instalación por cliente, un dueño.
 * `tienda_id` NO es multi-tenant, es jerarquía de negocio: ventas, cajas,
 * correlativos y (cuando llegue el bloque 5) existencias son por sucursal.
 *
 * El CATÁLOGO en cambio es global: un latte es el mismo en las tres
 * sucursales y el precio es único (§8.7 #2). Por eso `productos` no tiene
 * `tienda_id`. Confirmado el 15-ago-2026.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tiendas', function (Blueprint $table): void {
            $table->id();

            $table->string('codigo', 10)->unique()
                ->comment('Prefijo de correlativos y etiquetas. Ej: CENTRO');
            $table->string('nombre');
            $table->string('slug')->unique()
                ->comment('Ruta pública del menú: /catalogo/{slug} (§8.6)');

            $table->string('rtn', 14)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->string('whatsapp', 20)->nullable()
                ->comment('Número destino del pedido armado desde el menú web (§8.6)');
            $table->text('direccion')->nullable();

            $table->boolean('activa')->default(true);

            // ── Catálogo web público (§8.6 · D7) ────────────────────────
            $table->boolean('catalogo_activo')->default(false);
            $table->boolean('catalogo_publicar_por_defecto')->default(false)
                ->comment('D7: en cafetería va en true — todo lo que entra al menú es público. En retail queda false y la dueña publica uno por uno');

            // ── Reglas de venta por tienda (§8.3) ───────────────────────
            $table->boolean('permitir_existencia_negativa')->default(false)
                ->comment('§8.3 #6. Solo aplica a variantes con controla_existencia = true');
            $table->decimal('redondeo_efectivo', 5, 2)->default(0)
                ->comment('§8.3 #9: 0.00 | 0.05 | 0.50 | 1.00. El ajuste se registra como línea propia');

            // ── Módulo CAI activable por tienda (§8.5) ──────────────────
            $table->boolean('cai_activo')->default(false)
                ->comment('Apagado = ticket interno con leyenda NO VÁLIDO PARA CRÉDITO FISCAL');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();
        });

        DB::statement('
            ALTER TABLE tiendas
            ADD CONSTRAINT tiendas_redondeo_efectivo_valido
            CHECK (redondeo_efectivo IN (0, 0.05, 0.50, 1.00))
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('tiendas');
    }
};
