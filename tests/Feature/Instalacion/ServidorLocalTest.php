<?php

declare(strict_types=1);

use App\Providers\HealthServiceProvider;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule as Programador;
use Illuminate\Support\Facades\Schedule;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Checks\RedisCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;

/*
|--------------------------------------------------------------------------
| SERVIDOR LOCAL DE LA TIENDA — Windows, sin Redis ni Horizon (3-dic-2026)
|--------------------------------------------------------------------------
| La abarrotería de Cololaca corre el sistema en la PC de la caja. Ahí no
| hay Redis, ni Horizon (necesita pcntl), ni `df`, y el respaldo lo hace el
| script del kit. Con POS_SERVIDOR_LOCAL=true nada de eso se programa ni se
| revisa: si se programara, sería un error en el log cada minuto.
*/

/**
 * Los comandos que quedan programados con la bandera dada.
 *
 * @return list<string>
 */
function programadosCon(bool $servidorLocal): array
{
    config(['pos.servidor_local' => $servidorLocal]);

    $programador = new Programador;
    Schedule::swap($programador);

    require base_path('routes/console.php');

    return array_values(array_map(
        fn (Event $evento): string => (string) $evento->command,
        $programador->events(),
    ));
}

/**
 * @return array<int, class-string<Check>>
 */
function chequeosCon(bool $servidorLocal): array
{
    config(['pos.servidor_local' => $servidorLocal]);

    Health::clearChecks();
    (new HealthServiceProvider(app()))->boot();

    return Health::registeredChecks()->map(fn (Check $check): string => $check::class)->values()->all();
}

it('en la tienda no programa Horizon ni el respaldo de Laravel', function (): void {
    $comandos = implode("\n", programadosCon(true));

    expect(str_contains($comandos, 'horizon:snapshot'))->toBeFalse()
        ->and(str_contains($comandos, 'backup:run'))->toBeFalse()
        ->and(str_contains($comandos, 'health:check'))->toBeFalse()
        ->and(str_contains($comandos, 'queue:prune-failed'))->toBeTrue();
});

it('en el VPS sigue programando todo', function (): void {
    $comandos = implode("\n", programadosCon(false));

    expect($comandos)
        ->toContain('horizon:snapshot')
        ->toContain('backup:run')
        ->toContain('health:check');
});

it('en la tienda no revisa Redis ni el disco con df', function (): void {
    $enLaTienda = chequeosCon(true);
    $enElVps = chequeosCon(false);

    expect(in_array(RedisCheck::class, $enLaTienda, true))->toBeFalse()
        ->and(in_array(UsedDiskSpaceCheck::class, $enLaTienda, true))->toBeFalse()
        ->and(in_array(RedisCheck::class, $enElVps, true))->toBeTrue()
        ->and(in_array(UsedDiskSpaceCheck::class, $enElVps, true))->toBeTrue();
});
