<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\CajaSesion;
use Illuminate\Console\Command;

/**
 * ¿Se puede detener el sistema ahora para poner una versión nueva?
 * (5-dic-2026, actualizaciones automáticas).
 *
 *     php artisan pos:puede-actualizar   → código 0 = sí, 1 = no
 *
 * Lo pregunta el actualizador de Windows antes de instalar. La regla es una
 * sola: ningún turno de caja abierto. Con un turno abierto hay una cajera
 * que puede estar cobrando, y cortarle el sistema con la fila enfrente es
 * justo lo que no puede pasar. Los turnos olvidados se cierran solos a las
 * 11:59 p. m., así que de noche y al prender la PC esto casi siempre es sí.
 */
final class PuedeActualizarCommand extends Command
{
    /** @var string */
    protected $signature = 'pos:puede-actualizar';

    /** @var string */
    protected $description = 'Código 0 si se puede actualizar ahora (ningún turno de caja abierto), 1 si no';

    public function handle(): int
    {
        $abiertos = CajaSesion::query()->abiertas()->count();

        if ($abiertos > 0) {
            $this->line($abiertos === 1
                ? 'NO: hay un turno de caja abierto.'
                : "NO: hay {$abiertos} turnos de caja abiertos.");

            return self::FAILURE;
        }

        $this->line('SI: ningún turno de caja abierto.');

        return self::SUCCESS;
    }
}
