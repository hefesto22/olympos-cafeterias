<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Filament\Pages\Escritorio;
use App\Models\User;
use App\Support\EspejoDeConsulta;
use App\Support\Permisos;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| COPIA DE CONSULTA EN LA NUBE (4-dic-2026)
|--------------------------------------------------------------------------
| El VPS recibe la base de la tienda por replicación y la muestra en SOLO
| CONSULTA. Una escritura ahí chocaría con lo que llega de la tienda: todo lo
| que no sea "ver" se niega, la cajera no entra y arriba dice que es copia.
*/

function duenaDeLaCopia(): User
{
    $duena = User::factory()->create();
    $duena->assignRole(Role::findOrCreate(Rol::Duena->value, 'web'));

    foreach (['ViewAny:Venta', 'Create:Producto', Permisos::anularVenta()] as $permiso) {
        $duena->givePermissionTo(Permission::findOrCreate($permiso, 'web'));
    }

    return $duena;
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    Filament::setCurrentPanel('admin');
});

it('distingue ver de cambiar, en las dos formas de pedir permiso', function (string $habilidad, bool $permitido): void {
    expect(EspejoDeConsulta::permite($habilidad))->toBe($permitido);
})->with([
    'policy viewAny'      => ['viewAny', true],
    'policy view'         => ['view', true],
    'shield ver ventas'   => ['ViewAny:Venta', true],
    'shield ver reportes' => ['View:ReportesPage', true],
    'policy create'       => ['create', false],
    'policy update'       => ['update', false],
    'policy delete'       => ['delete', false],
    'shield crear'        => ['Create:Producto', false],
    'shield anular'       => ['Anular:Venta', false],
    'shield devolver'     => ['Devolver:Venta', false],
    'shield ajustar'      => ['Ajustar:Existencia', false],
    'la caja no se abre'  => ['View:PuntoDeVentaPage', false],
]);

it('en la copia la dueña ve pero no cambia; en la tienda, todo igual', function (): void {
    $duena = duenaDeLaCopia();

    config(['pos.espejo' => true]);

    expect($duena->can('ViewAny:Venta'))->toBeTrue()
        ->and($duena->can('Create:Producto'))->toBeFalse()
        ->and($duena->can(Permisos::anularVenta()))->toBeFalse();

    config(['pos.espejo' => false]);

    expect($duena->can('Create:Producto'))->toBeTrue()
        ->and($duena->can(Permisos::anularVenta()))->toBeTrue();
});

it('la cajera y el administrador no entran a la copia; la dueña sí', function (): void {
    $cajera = User::factory()->create(['is_active' => true]);
    $cajera->assignRole(Role::findOrCreate(Rol::Cajera->value, 'web'));
    $cajera->assignRole(Role::findOrCreate('panel_user', 'web'));

    $administrador = User::factory()->create(['is_active' => true]);
    $administrador->assignRole(Role::findOrCreate(Rol::Administrador->value, 'web'));
    $administrador->assignRole(Role::findOrCreate('panel_user', 'web'));

    $duena = duenaDeLaCopia();
    $duena->update(['is_active' => true]);
    $duena->assignRole(Role::findOrCreate('panel_user', 'web'));

    $panel = Filament::getPanel('admin');

    config(['pos.espejo' => true]);

    expect($cajera->canAccessPanel($panel))->toBeFalse()
        ->and($administrador->canAccessPanel($panel))->toBeFalse()
        ->and($duena->canAccessPanel($panel))->toBeTrue();

    config(['pos.espejo' => false]);

    expect($cajera->canAccessPanel($panel))->toBeTrue()
        ->and($administrador->canAccessPanel($panel))->toBeTrue();
});

it('arriba del panel dice que es una copia', function (): void {
    $this->actingAs(elCajero());
    $this->withoutVite();

    config(['pos.espejo' => true]);
    $this->get(Escritorio::getUrl())->assertOk()->assertSee('Copia de consulta');

    config(['pos.espejo' => false]);
    $this->get(Escritorio::getUrl())->assertOk()->assertDontSee('Copia de consulta');
});
