<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| TODO EN MAYÚSCULAS (6-dic-2026)
|--------------------------------------------------------------------------
| Mauricio, para el súper: "que todo sea en mayúsculas, menos los códigos de
| barras, ya que ahí vienen en minúsculas o mayúsculas". Es un ajuste de la
| tienda (dato, no código): la abarrotería lo trae encendido y una
| perfumería puede preferir «Chanel N° 5».
|
| Solo cambia lo que se guarda de aquí en adelante. Lo que ya está cargado se
| pasa con `php artisan pos:mayusculas`, a mano y después del respaldo.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->boolean('mayusculas')->default(false)
                ->comment('Productos, sabores, categorías, marcas, proveedores y clientes en mayúsculas');
        });

        // La instalación que ya es abarrotería lo trae encendido, como su preset.
        if (config('pos.negocio') === 'abarroteria') {
            DB::table('tiendas')->update(['mayusculas' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->dropColumn('mayusculas');
        });
    }
};
