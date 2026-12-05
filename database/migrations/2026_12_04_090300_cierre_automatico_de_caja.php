<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre automático de caja a las 11:59 p. m. (4-dic-2026).
 *
 * Pedido de Mauricio: la caja se cierra sola cada noche y queda PENDIENTE DE
 * REVISIÓN, por si se olvidaron de cerrarla. El sistema no puede contar el
 * efectivo: congela los totales y deja el conteo a ciegas para quien la
 * revise. Mientras tanto el turno ya no recibe ventas y se puede abrir otro.
 *
 *  · estado `por_revisar`: cerrada por el sistema, sin contado ni diferencia.
 *  · `cerrada_automaticamente`: queda para siempre, aunque después se cuente:
 *    un turno que se olvidó cerrar es un dato que la dueña quiere ver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->boolean('cerrada_automaticamente')->default(false)
                ->comment('La cerró el sistema a las 11:59 p. m. porque nadie la cerró');
        });

        DB::statement('ALTER TABLE caja_sesiones DROP CONSTRAINT caja_sesiones_estado_valido');
        DB::statement('ALTER TABLE caja_sesiones DROP CONSTRAINT caja_sesiones_cerrada_coherente');
        DB::statement("
            ALTER TABLE caja_sesiones
            ADD CONSTRAINT caja_sesiones_estado_valido CHECK (estado IN ('abierta', 'cerrada', 'por_revisar')),
            ADD CONSTRAINT caja_sesiones_cerrada_coherente CHECK (
                (estado = 'abierta' AND cerrada_en IS NULL)
                OR
                (estado IN ('cerrada', 'por_revisar') AND cerrada_en IS NOT NULL)
            ),
            ADD CONSTRAINT caja_sesiones_revision_sin_conteo CHECK (
                estado <> 'por_revisar' OR (monto_contado IS NULL AND diferencia IS NULL)
            )
        ");
    }

    public function down(): void
    {
        DB::statement("UPDATE caja_sesiones SET estado = 'cerrada', monto_contado = 0, diferencia = 0 WHERE estado = 'por_revisar'");
        DB::statement('ALTER TABLE caja_sesiones DROP CONSTRAINT caja_sesiones_revision_sin_conteo');
        DB::statement('ALTER TABLE caja_sesiones DROP CONSTRAINT caja_sesiones_estado_valido');
        DB::statement('ALTER TABLE caja_sesiones DROP CONSTRAINT caja_sesiones_cerrada_coherente');
        DB::statement("
            ALTER TABLE caja_sesiones
            ADD CONSTRAINT caja_sesiones_estado_valido CHECK (estado IN ('abierta', 'cerrada')),
            ADD CONSTRAINT caja_sesiones_cerrada_coherente CHECK (
                (estado = 'abierta' AND cerrada_en IS NULL)
                OR
                (estado = 'cerrada' AND cerrada_en IS NOT NULL)
            )
        ");

        Schema::table('caja_sesiones', function (Blueprint $table): void {
            $table->dropColumn('cerrada_automaticamente');
        });
    }
};
