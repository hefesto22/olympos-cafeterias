<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| 5-dic-2026: "que al darle cobrar se abra directo la ventana de impresión".
| Es configuración de la tienda, no código (§1.1): encendido por defecto; la
| tienda donde la mayoría no quiere papel lo apaga.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->boolean('imprimir_al_cobrar')->default(true)->after('ancho_ticket');
        });
    }

    public function down(): void
    {
        Schema::table('tiendas', function (Blueprint $table): void {
            $table->dropColumn('imprimir_al_cobrar');
        });
    }
};
