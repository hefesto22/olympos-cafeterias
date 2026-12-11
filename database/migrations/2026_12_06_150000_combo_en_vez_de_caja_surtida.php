<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| «CAJA SURTIDA» → «COMBO O CANASTA» (6-dic-2026)
|--------------------------------------------------------------------------
| El tipo confundía: la malteada de vainilla, chocolate y fresa se iba a
| cargar ahí, producto por producto, y eso no es lo rápido. Ese tipo es para
| mezclas de productos DISTINTOS; la caja surtida de los sabores de un mismo
| producto va en el producto, tipo «Abarrote por presentación».
*/
return new class extends Migration
{
    public function up(): void
    {
        DB::table('tipos_producto')
            ->where('slug', 'surtido')
            ->update(['nombre' => 'Combo o canasta (productos distintos)']);
    }

    public function down(): void
    {
        DB::table('tipos_producto')
            ->where('slug', 'surtido')
            ->update(['nombre' => 'Caja surtida (trae varios productos)']);
    }
};
