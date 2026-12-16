<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| CAMBIO DE COSTO EN EL KARDEX (15-dic-2026)
|--------------------------------------------------------------------------
| "En existencias que pueda cambiar el costo." Cambiar el costo de lo que hay
| cambia lo que VALE el inventario sin mover una sola unidad: queda como un
| movimiento `costo` de cantidad cero, con el valor que subió o bajó. Así el
| valor de la existencia sigue siendo la suma de su kardex.
|
| Solo agrega un tipo y afloja «cantidad <> 0» para él: no toca datos.
*/
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE movimientos_inventario DROP CONSTRAINT movimientos_tipo_valido');
        DB::statement('ALTER TABLE movimientos_inventario DROP CONSTRAINT movimientos_cantidad_no_cero');
        DB::statement("
            ALTER TABLE movimientos_inventario
            ADD CONSTRAINT movimientos_tipo_valido CHECK (
                tipo IN ('entrada', 'venta', 'anulacion_venta', 'anulacion_entrada', 'ajuste', 'devolucion', 'costo')
            ),
            ADD CONSTRAINT movimientos_cantidad_no_cero CHECK (cantidad <> 0 OR tipo = 'costo'),
            ADD CONSTRAINT movimientos_costo_sin_cantidad CHECK (tipo <> 'costo' OR (cantidad = 0 AND motivo IS NOT NULL))
        ");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE movimientos_inventario DROP CONSTRAINT movimientos_costo_sin_cantidad');
        DB::statement('ALTER TABLE movimientos_inventario DROP CONSTRAINT movimientos_cantidad_no_cero');
        DB::statement('ALTER TABLE movimientos_inventario DROP CONSTRAINT movimientos_tipo_valido');
        DB::statement("
            ALTER TABLE movimientos_inventario
            ADD CONSTRAINT movimientos_tipo_valido CHECK (
                tipo IN ('entrada', 'venta', 'anulacion_venta', 'anulacion_entrada', 'ajuste', 'devolucion')
            ),
            ADD CONSTRAINT movimientos_cantidad_no_cero CHECK (cantidad <> 0)
        ");
    }
};
