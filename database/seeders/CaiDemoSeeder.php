<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Cai;
use App\Models\Tienda;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * CAI DE PRUEBA — para ver cómo sale la factura, NO para facturar de verdad.
 *
 *     php artisan db:seed --class=CaiDemoSeeder
 *
 * ── Por qué esto NO es un detalle de desarrollo ──────────────────────────
 * Un CAI es una autorización del SAR. Este seeder inventa uno y además
 * ENCIENDE la facturación de la tienda, así que a partir de correrlo el
 * sistema deja de imprimir "NO VÁLIDO PARA CRÉDITO FISCAL" y empieza a
 * emitir documentos que dicen ser facturas.
 *
 * Entregarle a una clienta un papel con un CAI inventado es un problema
 * fiscal de la dueña, no un bug del sistema. Por eso:
 *
 *  · se niega a correr en producción, y no con un aviso — abortando;
 *  · el código es AAAAAA-BBBBBB-… , imposible de confundir con uno real;
 *  · el rango es corto a propósito (500), para que el aviso de "se está
 *    acabando" también se pueda probar sin esperar meses.
 *
 * Para volver a tickets internos: Configuración → Tiendas → Facturación, y
 * apagar el CAI. Las facturas ya emitidas conservan su número y su papel
 * (§8.4) — apagar el toggle no reescribe el pasado.
 */
class CaiDemoSeeder extends Seeder
{
    /** Hex válido y a la vez inconfundiblemente falso. */
    private const CODIGO = 'AAAAAA-BBBBBB-CCCCCC-DDDDDD-EEEEEE-FF';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException(
                'CaiDemoSeeder inventa un CAI y enciende la facturación. '.
                'En producción el CAI se carga desde Configuración → CAI con '.
                'los datos de la resolución del SAR.'
            );
        }

        $tienda = Tienda::query()->orderBy('id')->first();

        if (! $tienda instanceof Tienda) {
            throw new RuntimeException('No hay tiendas. Corré primero: php artisan db:seed --class=TiendaSeeder');
        }

        /*
         * Solo puede haber UN CAI activo por tienda: lo hace cumplir un índice
         * único parcial. Los anteriores se apagan en vez de borrarse, para
         * poder reimprimir las facturas que autorizaron.
         */
        Cai::query()->where('tienda_id', $tienda->id)->update(['activo' => false]);

        $cai = Cai::updateOrCreate(
            ['tienda_id' => $tienda->id, 'codigo' => self::CODIGO],
            [
                'establecimiento' => '000',
                'punto_emision'   => '001',
                'tipo_documento'  => '01',
                'rango_desde'     => 1,
                'rango_hasta'     => 500,
                'ultimo_emitido'  => 0,
                // Seis meses: suficiente para probar sin que venza a mitad de
                // una demostración.
                'fecha_limite_emision' => Carbon::today()->addMonths(6)->toDateString(),
                'activo'               => true,
            ]
        );

        $tienda->update(['cai_activo' => true]);

        $this->command?->warn('⚠️  CAI DE PRUEBA — este código NO lo emitió el SAR.');
        $this->command?->info("✓ CAI {$cai->codigo} en [{$tienda->codigo}] {$tienda->nombre}");
        $this->command?->info("✓ Rango {$cai->rangoDesdeFormateado()} a {$cai->rangoHastaFormateado()}");
        $this->command?->info('✓ Vence el '.$cai->fecha_limite_emision->format('d/m/Y'));
        $this->command?->info('✓ Facturación ENCENDIDA: la próxima venta sale como FACTURA.');
        $this->command?->line('  Para volver a tickets internos: Configuración → Tiendas → Facturación.');
    }
}
