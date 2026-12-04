<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Configuración de la instalación que se cambia desde el panel (13-oct-2026).
 *
 * Mauricio: "el admin debería poder cambiarlo desde el panel si quisiera y no
 * desde terminal". El tipo de negocio deja de vivir solo en el `.env`: se
 * guarda acá y `POS_NEGOCIO` queda como el valor de arranque de una
 * instalación nueva, mientras nadie haya elegido otro.
 *
 * Una sola fila (singleton). Va en su propia tabla y no en
 * `branding_settings` porque no es identidad visual: cambia qué módulos
 * existen y cómo cobra la caja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('configuracion_sistema', function (Blueprint $table): void {
            $table->id();
            $table->string('negocio', 30)->nullable()
                ->comment('Clave de config/pos.php. Null = se usa POS_NEGOCIO del .env');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('configuracion_sistema');
    }
};
