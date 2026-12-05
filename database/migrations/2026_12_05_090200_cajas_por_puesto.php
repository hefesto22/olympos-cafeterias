<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| VARIAS CAJAS POR TIENDA, CADA UNA CON SU CORTE (5-dic-2026)
|--------------------------------------------------------------------------
| "Cada caja tiene su propio corte. Un usuario cajero abre la caja y él es
| responsable de cerrarla y cuadrarla." Cambia la regla del 15-ago (una sola
| caja por tienda):
|
|   · `cajas`: los puestos de cobro (Caja 1, Caja 2…), cada uno con su cajón.
|   · Un turno pertenece a UNA caja y a UNA persona.
|   · Como máximo un turno abierto por caja, y uno por persona: nadie cobra
|     en dos cajones a la vez, ni dos personas en el mismo cajón.
|
| Las instalaciones existentes quedan con "Caja 1" y todos sus turnos en ella.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cajas', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tienda_id')->constrained('tiendas');
            $table->string('nombre', 60);
            $table->boolean('activa')->default(true);
            $table->timestamps();

            $table->unique(['tienda_id', 'nombre']);
            $table->index('tienda_id');
        });

        $ahora = Carbon::now();

        foreach (DB::table('tiendas')->pluck('id') as $tiendaId) {
            DB::table('cajas')->insert([
                'tienda_id'  => $tiendaId,
                'nombre'     => 'Caja 1',
                'activa'     => true,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }

        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->foreignId('caja_id')->nullable()->after('tienda_id')->constrained('cajas');
            $table->index('caja_id');
        });

        DB::statement('UPDATE caja_sesiones SET caja_id = (
            SELECT c.id FROM cajas c WHERE c.tienda_id = caja_sesiones.tienda_id ORDER BY c.id LIMIT 1
        )');
        DB::statement('ALTER TABLE caja_sesiones ALTER COLUMN caja_id SET NOT NULL');

        DB::statement('DROP INDEX IF EXISTS caja_sesiones_una_abierta_por_tienda');
        DB::statement("CREATE UNIQUE INDEX caja_sesiones_una_abierta_por_caja
            ON caja_sesiones (caja_id) WHERE estado = 'abierta'");
        DB::statement("CREATE UNIQUE INDEX caja_sesiones_una_abierta_por_usuario
            ON caja_sesiones (usuario_id) WHERE estado = 'abierta'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS caja_sesiones_una_abierta_por_usuario');
        DB::statement('DROP INDEX IF EXISTS caja_sesiones_una_abierta_por_caja');
        DB::statement("CREATE UNIQUE INDEX caja_sesiones_una_abierta_por_tienda
            ON caja_sesiones (tienda_id) WHERE estado = 'abierta'");

        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('caja_id');
        });

        Schema::dropIfExists('cajas');
    }
};
