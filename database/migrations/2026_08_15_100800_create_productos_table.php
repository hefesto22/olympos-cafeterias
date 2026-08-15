<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Producto padre del catálogo (§8.2).
 *
 * ⚠️ PROHIBIDAS LAS COLUMNAS DE RUBRO (§1.1). Si aparece `talla`, `onzas`,
 * `fragancia`, `tono`, `temperatura` o `material` como columna, el diseño se
 * rechaza. Eso vive en `atributos`. La prueba de la tesis del producto es que
 * esta tabla se vea idéntica en una cafetería y en una perfumería.
 *
 * ⚠️ SIN `tienda_id` — decisión confirmada el 15-ago-2026. El catálogo es
 * GLOBAL a la instalación porque el precio también lo es (§8.7 #2): un latte
 * es el mismo en las tres sucursales. Poner `tienda_id` aquí obligaría a
 * duplicar el menú entero cada vez que abre una sucursal.
 * `tienda_id` va en ventas, cajas, correlativos y existencias.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('productos', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tipo_producto_id')
                ->constrained('tipos_producto')->restrictOnDelete();
            $table->foreignId('categoria_id')
                ->constrained('categorias')->restrictOnDelete();
            $table->foreignId('marca_id')->nullable()
                ->constrained('marcas')->nullOnDelete();
            $table->foreignId('unidad_id')
                ->constrained('unidades')->restrictOnDelete();

            $table->string('nombre');
            $table->string('slug')->unique();
            $table->text('descripcion')->nullable()
                ->comment('Visible en el menú público. Sin datos internos');

            $table->boolean('activo')->default(true);

            // ── Vitrina pública (§8.6 · §9.G · D7) ──────────────────────
            $table->boolean('publicar_en_catalogo')->default(false)
                ->comment('Default false por seguridad. El valor inicial al crear lo decide tiendas.catalogo_publicar_por_defecto');
            $table->unsignedSmallInteger('orden_menu')->default(0);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deleted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->softDeletes();
            $table->timestamps();

            // Consulta del menú público: activos + publicados, ordenados.
            $table->index(['activo', 'publicar_en_catalogo', 'orden_menu'], 'productos_menu_publico_idx');
            // Consulta de la pantalla de venta: por categoría.
            $table->index(['categoria_id', 'activo']);
            $table->index('tipo_producto_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('productos');
    }
};
