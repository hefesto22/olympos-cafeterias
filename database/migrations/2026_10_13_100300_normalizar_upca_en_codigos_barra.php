<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * §9.F3 — los UPC-A ya guardados con 12 dígitos pasan a EAN-13.
 *
 * Desde el 13-oct-2026 todo código se normaliza a 13 dígitos al guardar Y al
 * buscar. Un código que hubiera quedado guardado con 12 no se volvería a
 * encontrar nunca, porque la búsqueda ya llega con el 0 adelante.
 *
 * ⚠️ Toca datos existentes. Es seguro porque:
 *   · solo cambia códigos de EXACTAMENTE 12 dígitos numéricos;
 *   · si la forma de 13 ya existe (el mismo producto cargado dos veces), NO
 *     toca esa fila: ahí hay que decidir a mano cuál queda;
 *   · es idempotente: correrla dos veces no hace nada la segunda.
 *
 * Sin `down()` que deshaga: no hay forma de saber cuáles venían con 12.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("
            UPDATE codigos_barra AS c
            SET codigo = '0' || c.codigo
            WHERE c.codigo ~ '^[0-9]{12}$'
              AND NOT EXISTS (
                  SELECT 1 FROM codigos_barra AS otro WHERE otro.codigo = '0' || c.codigo
              )
        ");
    }

    public function down(): void
    {
        // Irreversible a propósito: ver el docblock.
    }
};
