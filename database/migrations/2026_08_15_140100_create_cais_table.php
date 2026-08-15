<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CAI — Código de Autorización de Impresión del SAR (§8.5).
 *
 * El SAR no autoriza "facturar": autoriza un RANGO CONCRETO de números y una
 * FECHA LÍMITE. Emitir fuera de cualquiera de los dos es emitir un documento
 * inválido, y el problema no lo tiene el sistema — lo tiene la dueña.
 *
 * Por eso los dos límites son datos de primera clase con CHECK en la base, no
 * validaciones de PHP que se pueden saltar: el número autorizado se agota, y
 * el sistema tiene que negarse antes de imprimir, no después.
 *
 * ── El número fiscal no es el correlativo interno ────────────────────────
 * `ventas.numero` es PRINCIPAL-000001: numeración propia, sirve para operar y
 * existe desde el día uno. `ventas.numero_fiscal` es 000-001-01-00000001: lo
 * asigna el CAI y solo existe si la tienda tiene el CAI encendido. Son dos
 * series independientes y las dos se imprimen.
 *
 * ── Un solo CAI activo por tienda ────────────────────────────────────────
 * Lo hace cumplir un índice único parcial. Dos CAI activos significan dos
 * series corriendo a la vez y números repetidos ante el SAR.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cais', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();

            $table->string('codigo', 41)
                ->comment('El CAI tal como lo emitió el SAR: XXXXXX-XXXXXX-XXXXXX-XXXXXX-XXXXXX-XX');

            // Los tres segmentos que arman el número fiscal junto al
            // correlativo: 000-001-01-00000001.
            $table->string('establecimiento', 3)
                ->comment('Los 3 primeros dígitos del número fiscal. Lo asigna el SAR por local');
            $table->string('punto_emision', 3)
                ->comment('Caja o punto de emisión dentro del establecimiento');
            $table->string('tipo_documento', 2)->default('01')
                ->comment('01 = factura. Lo define el SAR en la resolución');

            $table->unsignedBigInteger('rango_desde')
                ->comment('Primer correlativo autorizado');
            $table->unsignedBigInteger('rango_hasta')
                ->comment('Último correlativo autorizado. Pasado esto no se emite más');
            $table->unsignedBigInteger('ultimo_emitido')->default(0)
                ->comment('0 = todavía no se emitió ninguno con este CAI');

            $table->date('fecha_limite_emision')
                ->comment('§8.5: pasada esta fecha el CAI no autoriza nada, aunque queden números');

            $table->boolean('activo')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tienda_id', 'activo']);
        });

        /*
         * Índice único PARCIAL: solo una fila activa por tienda. Los CAI
         * vencidos se conservan —hay que poder reimprimir una factura del año
         * pasado— pero no pueden competir por emitir.
         */
        DB::statement('
            CREATE UNIQUE INDEX cais_uno_activo_por_tienda
            ON cais (tienda_id) WHERE activo
        ');

        DB::statement("
            ALTER TABLE cais
            ADD CONSTRAINT cais_codigo_formato CHECK (
                codigo ~ '^[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{6}-[A-F0-9]{2}$'
            ),
            ADD CONSTRAINT cais_segmentos_numericos CHECK (
                establecimiento ~ '^[0-9]{3}$'
                AND punto_emision ~ '^[0-9]{3}$'
                AND tipo_documento ~ '^[0-9]{2}$'
            ),
            ADD CONSTRAINT cais_rango_valido CHECK (
                rango_desde >= 1 AND rango_hasta >= rango_desde
            ),
            ADD CONSTRAINT cais_emision_dentro_del_rango CHECK (
                ultimo_emitido = 0
                OR (ultimo_emitido >= rango_desde AND ultimo_emitido <= rango_hasta)
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('cais');
    }
};
