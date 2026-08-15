<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabla de bitácora de spatie/laravel-activitylog v5.
 *
 * v5 consolidó en UNA sola migración lo que v4 repartía en tres
 * (create + add_event + add_batch_uuid) y cambió el esquema:
 *
 *  - `attribute_changes` (NUEVA): guarda los cambios del modelo
 *    (`attributes` y `old`). Antes vivían dentro de `properties`.
 *  - `properties`: ahora guarda SOLO datos propios puestos con
 *    withProperties().
 *  - `batch_uuid`: ELIMINADA. El sistema de lotes se quitó en v5.
 *
 * Se escribe con el nombre de tabla literal porque v5 quitó las claves
 * de config `table_name` y `database_connection`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_log', function (Blueprint $table): void {
            $table->id();
            $table->string('log_name')->nullable()->index();
            $table->text('description');
            $table->nullableMorphs('subject', 'subject');
            $table->string('event')->nullable();
            $table->nullableMorphs('causer', 'causer');
            $table->json('attribute_changes')->nullable();
            $table->json('properties')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_log');
    }
};
