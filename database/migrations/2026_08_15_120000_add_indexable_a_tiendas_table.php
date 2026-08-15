<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §9.G.10 — robots.txt configurable por tienda.
 *
 * "Hay dueñas que quieren aparecer en Google y dueñas que no quieren que la
 * competencia les copie precios. Es un toggle, no una decisión nuestra."
 *
 * Default `false`: el catálogo nace fuera de los buscadores. Aparecer en
 * Google es una decisión explícita, igual que publicar un producto (§9.G.4).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->boolean('indexable')->default(false)->after('catalogo_publicar_por_defecto')
                ->comment('§9.G.10: si el menú público aparece o no en buscadores');
        });
    }

    public function down(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->dropColumn('indexable');
        });
    }
};
