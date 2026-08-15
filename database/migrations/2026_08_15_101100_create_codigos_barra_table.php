<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Códigos de barra de una variante (§8.2 · §9.F).
 *
 * TABLA APARTE, NO COLUMNA. Una misma variante puede tener el EAN del
 * fabricante Y el interno impreso por la tienda, y dos proveedores mandan
 * códigos distintos del mismo producto.
 *
 * `codigo` es ÚNICO GLOBAL: un código no puede apuntar a dos variantes.
 * Ahí es exactamente donde nacen los faltantes de inventario.
 *
 * En cafetería el escaneo es secundario — el menú se toca en pantalla — y
 * aplica sobre todo al retail empacado: agua, snacks, bolsa de café en grano.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('codigos_barra', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('variante_id')
                ->constrained('variantes')->cascadeOnDelete();

            $table->string('codigo', 64)->unique()
                ->comment('ÚNICO GLOBAL. Normalizado (sin espacios ni saltos) antes de guardar — §9.F');
            $table->string('tipo', 12)->default('interno')
                ->comment('ean13 | ean8 | upca | code128 | interno');
            $table->boolean('es_principal')->default(false)
                ->comment('El que se imprime en la etiqueta y en el ticket');

            $table->timestamps();

            $table->index('variante_id');
        });

        DB::statement("
            ALTER TABLE codigos_barra
            ADD CONSTRAINT codigos_barra_tipo_valido
            CHECK (tipo IN ('ean13', 'ean8', 'upca', 'code128', 'interno'))
        ");

        /*
         * Índice único PARCIAL: como máximo UN código principal por variante.
         * Postgres lo resuelve nativamente; en MySQL habría que emularlo con un
         * trigger. Es una de las razones de la regla de paridad de §7.1.
         */
        DB::statement('
            CREATE UNIQUE INDEX codigos_barra_un_principal_por_variante
            ON codigos_barra (variante_id)
            WHERE es_principal
        ');
    }

    public function down(): void
    {
        Schema::dropIfExists('codigos_barra');
    }
};
