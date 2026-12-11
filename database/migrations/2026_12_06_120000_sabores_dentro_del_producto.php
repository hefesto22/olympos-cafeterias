<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| SABORES DENTRO DEL PRODUCTO (6-dic-2026)
|--------------------------------------------------------------------------
| Mauricio: "son 3 unidades de presentación, vainilla, fresa, chocolate: debe
| poder crearse desde acá, al crear el producto y sus presentaciones".
| Como un súper grande (artículo genérico con variantes): «Malteada» con sus
| sabores adentro, cada sabor con su código y su existencia, su caja de un
| sabor y la caja surtida.
|
| El sabor es un atributo más del tipo Abarrote, pero sus valores no son una
| lista fija como la Presentación: se escriben en el producto (Vainilla,
| Mango, Original, Light…). Eso es `valores_libres`: dato, no código (§1.1).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('atributos', function (Blueprint $table): void {
            $table->boolean('valores_libres')->default(false)
                ->comment('Los valores se escriben en el producto (sabores), no se eligen de una lista fija');
        });

        /*
         * Las presentaciones creadas desde el 5-dic nacían con una fila de
         * existencia en cero antes de engancharse a su base, y salían en
         * Existencias como otro producto. Las que nunca se movieron se borran:
         * el fardo descuenta de la unidad, no tiene estante propio.
         */
        DB::statement('
            DELETE FROM existencias e
            USING variantes v
            WHERE v.id = e.variante_id
              AND v.variante_base_id IS NOT NULL
              AND e.cantidad = 0
              AND NOT EXISTS (
                  SELECT 1 FROM movimientos_inventario m
                  WHERE m.variante_id = e.variante_id AND m.tienda_id = e.tienda_id
              )
        ');

        $abarrote = DB::table('tipos_producto')->where('slug', 'abarrote')->value('id');

        if ($abarrote === null) {
            return;
        }

        $existe = DB::table('atributos')
            ->where('tipo_producto_id', $abarrote)
            ->where('nombre', 'Sabor o variedad')
            ->exists();

        if (! $existe) {
            $ahora = Carbon::now();

            DB::table('atributos')->insert([
                'tipo_producto_id' => $abarrote,
                'nombre'           => 'Sabor o variedad',
                'orden'            => 1,
                'genera_variante'  => true,
                'valores_libres'   => true,
                'created_at'       => $ahora,
                'updated_at'       => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('atributos', function (Blueprint $table): void {
            $table->dropColumn('valores_libres');
        });
    }
};
