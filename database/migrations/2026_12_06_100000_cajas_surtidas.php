<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| CAJAS SURTIDAS (6-dic-2026)
|--------------------------------------------------------------------------
| Mauricio: "una caja trae un código de barras y esa caja trae 3
| presentaciones, cada una con su código distinto: vainilla, chocolate y
| fresa; y a veces la caja trae de una sola".
|
| · Cada sabor es su producto, con su existencia (decisión: "por sabor").
| · La caja de UN sabor es un empaque del sabor con su código propio: no
|   necesita nada nuevo en la base.
| · La caja SURTIDA es un producto que no tiene existencia propia: dice qué
|   trae (`variante_componentes`). Venderla descuenta de cada sabor; al
|   recibirla, la entrada la abre en sus sabores para corregir el reparto.
| · Lo que sacó cada venta queda congelado en `venta_linea_componentes`
|   (§8.4): si mañana la caja cambia de reparto, la devolución de una venta
|   de hoy devuelve lo que salió hoy, al costo de hoy.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tipos_producto', function (Blueprint $table): void {
            $table->boolean('es_surtido')->default(false)
                ->comment('Sus productos traen otros adentro (caja surtida): no llevan existencia propia');
        });

        Schema::create('variante_componentes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('variante_id')->comment('La caja surtida')->constrained('variantes')->cascadeOnDelete();
            $table->foreignId('componente_id')->comment('Lo que trae: un producto con existencia')->constrained('variantes')->cascadeOnDelete();
            $table->decimal('cantidad', 14, 3)->comment('Cuántas trae de ese producto');
            $table->timestamps();

            $table->unique(['variante_id', 'componente_id']);
            $table->index('componente_id');
        });

        DB::statement('ALTER TABLE variante_componentes ADD CONSTRAINT variante_componentes_cantidad_positiva CHECK (cantidad > 0)');
        DB::statement('ALTER TABLE variante_componentes ADD CONSTRAINT variante_componentes_no_a_si_misma CHECK (variante_id <> componente_id)');

        Schema::create('venta_linea_componentes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('venta_linea_id')->constrained('venta_lineas')->cascadeOnDelete();
            $table->foreignId('variante_id')->comment('El producto que salió del kardex')->constrained('variantes');
            $table->decimal('cantidad', 14, 3)->comment('Total que salió por la línea entera');
            $table->decimal('costo_unitario', 14, 4)->comment('Costo con que salió, congelado');
            $table->timestamps();

            $table->index('venta_linea_id');
            $table->index('variante_id');
        });

        DB::statement('ALTER TABLE venta_linea_componentes ADD CONSTRAINT venta_linea_componentes_cantidad_positiva CHECK (cantidad > 0)');
        DB::statement('ALTER TABLE venta_linea_componentes ADD CONSTRAINT venta_linea_componentes_costo_no_negativo CHECK (costo_unitario >= 0)');

        // Las tiendas ya instaladas con el perfil de abarrotería reciben el
        // tipo sin correr el seeder. La hora la pone PHP (§7.5).
        if (DB::table('tipos_producto')->where('slug', 'abarrote')->exists()
            && ! DB::table('tipos_producto')->where('slug', 'surtido')->exists()) {
            $ahora = Carbon::now();

            DB::table('tipos_producto')->insert([
                'nombre'     => 'Caja surtida (trae varios productos)',
                'slug'       => 'surtido',
                'orden'      => (int) DB::table('tipos_producto')->max('orden') + 1,
                'activo'     => true,
                'es_surtido' => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('venta_linea_componentes');
        Schema::dropIfExists('variante_componentes');

        Schema::table('tipos_producto', function (Blueprint $table): void {
            $table->dropColumn('es_surtido');
        });
    }
};
