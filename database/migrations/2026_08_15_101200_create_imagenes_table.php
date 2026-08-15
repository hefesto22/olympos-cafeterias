<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Imágenes del catálogo. Polimórficas: cuelgan de producto, variante o
 * categoría.
 *
 * El menú digital (D7) las necesita desde el día uno: una cafetería sin fotos
 * no tiene menú, tiene una lista de precios. Y la vitrina es pública, así que
 * aquí NO va ningún dato interno (§9.G).
 *
 * Por qué polimórfica y no una columna en productos: la mayoría de las veces
 * la foto es del producto (un latte se ve igual en 8 y en 16 oz), pero un
 * labial SÍ necesita foto por tono. Resolverlo después obliga a migrar rutas
 * de archivos ya subidos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imagenes', function (Blueprint $table): void {
            $table->id();

            $table->morphs('imageable');

            $table->string('ruta')
                ->comment('Relativa al disco public. Nunca una URL absoluta');
            $table->string('alt')->nullable()
                ->comment('Texto alternativo: accesibilidad y SEO del menú público');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('es_principal')->default(false)
                ->comment('La que sale en la tarjeta del menú y en la pantalla de venta');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Una sola imagen principal por entidad — índice único parcial.
        DB::statement('
            CREATE UNIQUE INDEX imagenes_una_principal_por_entidad
            ON imagenes (imageable_type, imageable_id)
            WHERE es_principal
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('imagenes');
    }
};
