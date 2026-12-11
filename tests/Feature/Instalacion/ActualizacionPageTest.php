<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Filament\Pages\ActualizacionPage;
use App\Models\User;
use Database\Seeders\TiendaSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| SISTEMA → ACTUALIZACIÓN (5-dic-2026)
|--------------------------------------------------------------------------
| "Un botón que diga Actualización y le dé Instalar ahora". La página no
| instala: deja el aviso instalar-ahora.txt y lanza la tarea de Windows.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $carpeta = sys_get_temp_dir().'/olympo-actualizaciones-'.bin2hex(random_bytes(4));
    mkdir($carpeta);
    config(['pos.servidor_local' => true, 'pos.actualizaciones.carpeta' => $carpeta]);
    Process::fake();
});

afterEach(function (): void {
    foreach (glob(carpetaDeActualizaciones().'/*') ?: [] as $archivo) {
        unlink($archivo);
    }
    rmdir(carpetaDeActualizaciones());
});

function carpetaDeActualizaciones(): string
{
    return (string) config('pos.actualizaciones.carpeta');
}

function estadoDelActualizador(string $carpeta, string $disponible): void
{
    // Como lo escribe PowerShell 5.1: UTF-8 con BOM.
    file_put_contents($carpeta.'/estado.json', "\xEF\xBB\xBF".json_encode([
        'revisado'   => '05/12/2026 13:00',
        'disponible' => $disponible,
        'lista'      => true,
        'mensaje'    => 'Lista para instalar (firma verificada)',
    ]));
}

function conRol(Rol $rol): User
{
    $usuario = User::factory()->create(['is_active' => true]);
    $usuario->assignRole(Role::findOrCreate($rol->value, 'web'));

    return $usuario;
}

it('la ven la dueña, soporte y la cajera; el administrador no', function (): void {
    $this->actingAs(conRol(Rol::Duena));
    expect(ActualizacionPage::canAccess())->toBeTrue();

    $this->actingAs(elCajero());
    expect(ActualizacionPage::canAccess())->toBeTrue();

    // 11-dic-2026: "que la cajera también pueda descargar las actualizaciones".
    $this->actingAs(conRol(Rol::Cajera));
    expect(ActualizacionPage::canAccess())->toBeTrue();

    $this->actingAs(conRol(Rol::Administrador));
    expect(ActualizacionPage::canAccess())->toBeFalse();
});

it('solo existe en la PC de la tienda, no en la copia en la nube', function (): void {
    $this->actingAs(conRol(Rol::Duena));

    config(['pos.servidor_local' => false]);
    expect(ActualizacionPage::canAccess())->toBeFalse();

    config(['pos.servidor_local' => true, 'pos.espejo' => true]);
    expect(ActualizacionPage::canAccess())->toBeFalse();
});

it('muestra la versión nueva y al instalar deja el aviso y lanza la tarea', function (): void {
    estadoDelActualizador(carpetaDeActualizaciones(), '2999-12-31_2359');
    $this->actingAs(elCajero());

    Livewire::test(ActualizacionPage::class)
        ->assertSee('31/12/2999 23:59')
        ->callAction(TestAction::make('instalar'))
        ->assertSet('instalando', true);

    expect(is_file(carpetaDeActualizaciones().'/instalar-ahora.txt'))->toBeTrue();
    Process::assertRan(fn ($proceso): bool => $proceso->command === ['schtasks', '/Run', '/TN', 'Olympo - Actualizador']);
});

it('con un turno de caja abierto no instala', function (): void {
    estadoDelActualizador(carpetaDeActualizaciones(), '2999-12-31_2359');
    $this->actingAs(elCajero());
    turnoAbierto();

    Livewire::test(ActualizacionPage::class)
        ->callAction(TestAction::make('instalar'))
        ->assertSet('instalando', false)
        ->assertNotified('No se instaló');

    expect(is_file(carpetaDeActualizaciones().'/instalar-ahora.txt'))->toBeFalse();
    Process::assertNothingRan();
});

it('sin versión nueva no hay botón de instalar', function (): void {
    // Igual a la instalada (en los tests no hay archivo VERSION).
    estadoDelActualizador(carpetaDeActualizaciones(), '0000-00-00_0000');
    $this->actingAs(elCajero());

    Livewire::test(ActualizacionPage::class)
        ->assertSee('Está al día')
        ->assertActionHidden(TestAction::make('instalar'));
});
