<?php

declare(strict_types=1);

use App\Domain\ValueObjects\RTN;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clientes con RTN, para facturar a nombre de una persona o empresa (§8.5).
 *
 * ── Por qué existe esta tabla ────────────────────────────────────────────
 * Una factura con crédito fiscal lleva el nombre y el RTN de quien compra. Sin
 * esta tabla, la cajera los teclea de nuevo cada vez que el mismo contador
 * viene a almorzar — catorce dígitos, a mano, con la clienta esperando. Se
 * guardan una vez y después se buscan.
 *
 * ── El RTN es único, pero puede faltar ───────────────────────────────────
 * Una empresa habitual sin RTN a mano se registra igual por nombre y el dato
 * se completa después. Por eso la columna es nullable y el único es PARCIAL:
 * en Postgres un UNIQUE normal deja pasar cualquier cantidad de NULL, y eso
 * está bien acá, pero un índice parcial lo deja explícito y no depende de esa
 * sutileza para ser correcto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clientes', function (Blueprint $table): void {
            $table->id();

            $table->string('nombre')
                ->comment('Nombre o razón social, tal como va impreso en la factura');

            $table->string('rtn', RTN::LONGITUD)->nullable()
                ->comment('14 dígitos. Nullable: un cliente se puede registrar y completarlo después');

            $table->string('telefono', 20)->nullable();
            $table->string('correo')->nullable();
            $table->text('notas')->nullable();

            $table->boolean('activo')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('nombre');
        });

        /*
         * Único PARCIAL: dos clientes no pueden compartir RTN, pero puede
         * haber muchos sin RTN. Es la misma herramienta que usa el CAI activo
         * por tienda.
         */
        DB::statement('
            CREATE UNIQUE INDEX clientes_rtn_unico
            ON clientes (rtn) WHERE rtn IS NOT NULL
        ');

        DB::statement("
            ALTER TABLE clientes
            ADD CONSTRAINT clientes_rtn_formato CHECK (
                rtn IS NULL OR rtn ~ '^[0-9]{14}$'
            ),
            ADD CONSTRAINT clientes_nombre_no_vacio CHECK (
                length(btrim(nombre)) > 0
            )
        ");
    }

    public function down(): void
    {
        Schema::dropIfExists('clientes');
    }
};
