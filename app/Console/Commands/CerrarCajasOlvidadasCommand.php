<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Caja\CierreAutomaticoService;
use Illuminate\Console\Command;

/**
 * Cierra a las 11:59 p. m. los turnos que nadie cerró (4-dic-2026). Lo corre
 * el programador cada minuto; si no hay nada que cerrar no hace nada.
 *
 *     php artisan pos:cerrar-cajas
 */
final class CerrarCajasOlvidadasCommand extends Command
{
    /** @var string */
    protected $signature = 'pos:cerrar-cajas';

    /** @var string */
    protected $description = 'Cierra los turnos de caja olvidados (11:59 p. m.) y los deja pendientes de revisión';

    public function handle(CierreAutomaticoService $servicio): int
    {
        $cerradas = $servicio->cerrarLasOlvidadas();

        if ($cerradas > 0) {
            $this->info("✓ {$cerradas} turno(s) cerrado(s) automáticamente: pendientes de revisión.");
        }

        return self::SUCCESS;
    }
}
