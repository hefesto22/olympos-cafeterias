<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| EXISTENCIA EN CERO PARA LO QUE YA ESTÁ CREADO (5-dic-2026)
|--------------------------------------------------------------------------
| Desde hoy un producto que lleva inventario nace con su fila de existencia
| (Variante::booted). Los que ya estaban creados sin ningún ingreso no
| aparecían en Existencias y no se les podía ajustar: se les crea en cero.
*/
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('
            INSERT INTO existencias (tienda_id, variante_id, cantidad, costo_promedio, valor, revisar, created_at, updated_at)
            SELECT t.id, v.id, 0, GREATEST(COALESCE(v.costo, 0), 0), 0, false, NOW(), NOW()
            FROM variantes v
            CROSS JOIN tiendas t
            WHERE v.variante_base_id IS NULL
              AND v.controla_existencia
              AND v.deleted_at IS NULL
              AND NOT EXISTS (
                  SELECT 1 FROM existencias e WHERE e.tienda_id = t.id AND e.variante_id = v.id
              )
        ');
    }

    public function down(): void
    {
        // Las filas en cero sin movimientos no estorban: no se borran.
    }
};
