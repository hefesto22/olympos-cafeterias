<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\NegocioException;
use App\Models\Tienda;
use App\Services\Configuracion\CambiarNegocioService;
use App\Support\Negocio;
use Illuminate\Console\Command;

/**
 * Elige el tipo de negocio desde la terminal. Hace lo mismo que el panel
 * (Sistema → Tipo de negocio): los dos pasan por CambiarNegocioService.
 *
 *     php artisan pos:instalar abarroteria
 *     php artisan pos:instalar              ← el ya elegido, o POS_NEGOCIO
 *
 * ⚠️ Deja las tiendas con los valores de arranque del negocio y PISA lo que
 * la dueña haya cambiado en Configuración → Tiendas. Para sembrar el perfil
 * sin tocar las tiendas: `--solo-perfil`.
 *
 * NO es interactivo a propósito: corre igual en la Mac que en el VPS.
 */
final class InstalarNegocioCommand extends Command
{
    /** @var string */
    protected $signature = 'pos:instalar
        {negocio? : cafeteria | abarroteria. Sin esto se usa el ya elegido, o POS_NEGOCIO del .env}
        {--solo-perfil : Siembra el perfil del rubro sin tocar la configuración de las tiendas}';

    /** @var string */
    protected $description = 'Elige el tipo de negocio, siembra su perfil y configura las tiendas para ese negocio';

    public function handle(CambiarNegocioService $servicio): int
    {
        if (Tienda::query()->doesntExist()) {
            $this->error('No hay ninguna tienda. Corré primero: php artisan migrate --seed');

            return self::FAILURE;
        }

        try {
            $argumento = $this->argument('negocio');
            $clave = is_string($argumento) && $argumento !== '' ? $argumento : Negocio::actual()->clave();

            $negocio = $servicio->cambiar($clave, configurarTiendas: ! $this->option('solo-perfil'));
        } catch (NegocioException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("✓ Negocio: {$negocio->nombre()}. Perfil sembrado.");

        if (! $this->option('solo-perfil')) {
            $this->table(
                ['Código', 'Tienda configurada'],
                Tienda::query()->orderBy('id')->get(['codigo', 'nombre'])->map(fn (Tienda $t): array => [$t->codigo, $t->nombre])->all(),
            );

            foreach ($negocio->presetTienda() as $columna => $valor) {
                $this->line(sprintf('  %-32s %s', $columna, is_bool($valor) ? ($valor ? 'sí' : 'no') : $valor));
            }
        }

        $this->newLine();
        $this->line('Módulos: '.$this->modulos($negocio));

        return self::SUCCESS;
    }

    private function modulos(Negocio $negocio): string
    {
        $partes = [];

        foreach (['inventario', 'gastos', 'modificadores'] as $modulo) {
            $partes[] = $modulo.' '.($negocio->usa($modulo) ? '✓' : '—');
        }

        return implode(' · ', $partes);
    }
}
