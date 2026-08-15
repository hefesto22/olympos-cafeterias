<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ancho del ticket térmico (§8.7 #9, respondida el 15-ago-2026: AMBAS).
 *
 * La primera cafetería tendrá una impresora de 80 mm y la perfumería de la
 * esquina una de 58, y ninguna debe obligar a tocar código (§1.1).
 *
 * La plantilla se diseña a 58 y escala a 80, NUNCA al revés: lo que entra en
 * el angosto entra en el ancho. En 58 mm caben ~32 caracteres por línea en
 * monoespaciada; en 80 mm, ~48.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->unsignedSmallInteger('ancho_ticket')->default(80)->after('cai_activo')
                ->comment('Milímetros del papel térmico: 58 u 80');
        });

        DB::statement('
            ALTER TABLE tiendas
            ADD CONSTRAINT tiendas_ancho_ticket_valido
            CHECK (ancho_ticket IN (58, 80))
        ');
    }

    public function down(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->dropColumn('ancho_ticket');
        });
    }
};
