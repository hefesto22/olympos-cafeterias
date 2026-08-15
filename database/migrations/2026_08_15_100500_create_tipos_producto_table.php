<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EL CORAZÓN DEL PRODUCTO (§8.2). DATO SEMBRADO, jamás un enum.
 *
 * Define QUÉ ATRIBUTOS aplican a los productos de ese tipo y, vía el
 * pivote con grupos_modificador, QUÉ EXTRAS se pueden pedir.
 *
 * NO es global de la instalación: varios tipos vivos en la misma tienda.
 * Cafetería: Bebida caliente, Bebida fría, Repostería, Empacado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipos_producto', function (Blueprint $table): void {
            $table->id();
            $table->string('nombre');
            $table->string('slug')->unique();
            $table->unsignedSmallInteger('orden')->default(0);
            $table->boolean('activo')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tipos_producto');
    }
};
