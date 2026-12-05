<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Models\User;
use Database\Seeders\RolesDeCafeteriaSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| USUARIOS DE PRUEBA DE UNA INSTALACIÓN (5-dic-2026)
|--------------------------------------------------------------------------
| "Creá usuarios de prueba, 2 cajeros y un administrador, para probarlo en
| una computadora Windows." Lo que importa: que entren con su rol, que
| correrlo dos veces no duplique, y que se puedan apagar antes de abrir.
*/

beforeEach(function (): void {
    $this->seed(RoleSeeder::class);
    $this->seed(RolesDeCafeteriaSeeder::class);
});

function deLaPrueba(string $correo): User
{
    return User::query()->where('email', $correo)->firstOrFail();
}

it('crea un administrador y dos cajeros que entran al panel con la misma clave', function (): void {
    $this->artisan('pos:usuarios-prueba', ['--clave' => 'clave-de-prueba'])
        ->assertSuccessful()
        ->expectsOutputToContain('administrador@prueba.test');

    $panel = Filament::getPanel('admin');

    $administrador = deLaPrueba('administrador@prueba.test');
    $cajero1 = deLaPrueba('cajero1@prueba.test');
    $cajero2 = deLaPrueba('cajero2@prueba.test');

    expect($administrador->hasRole(Rol::Administrador->value))->toBeTrue()
        ->and($cajero1->hasRole(Rol::Cajera->value))->toBeTrue()
        ->and($cajero2->hasRole(Rol::Cajera->value))->toBeTrue();

    foreach ([$administrador, $cajero1, $cajero2] as $usuario) {
        // Desde la consola Shield no pone panel_user: sin él no se entra.
        expect($usuario->canAccessPanel($panel))->toBeTrue()
            ->and(Hash::check('clave-de-prueba', $usuario->password))->toBeTrue();
    }
});

it('correrlo otra vez no duplica: reactiva y cambia la clave', function (): void {
    $this->artisan('pos:usuarios-prueba', ['--clave' => 'primera-clave'])->assertSuccessful();
    $this->artisan('pos:usuarios-prueba', ['--desactivar' => true])->assertSuccessful();
    $this->artisan('pos:usuarios-prueba', ['--clave' => 'segunda-clave'])->assertSuccessful();

    $cajero = deLaPrueba('cajero1@prueba.test');

    expect(User::query()->where('email', 'like', '%@prueba.test')->count())->toBe(3)
        ->and($cajero->is_active)->toBeTrue()
        ->and(Hash::check('segunda-clave', $cajero->password))->toBeTrue()
        ->and($cajero->getRoleNames()->all())->toHaveCount(2);
});

it('sin clave genera una fácil de escribir y la muestra', function (): void {
    $this->artisan('pos:usuarios-prueba')
        ->assertSuccessful()
        ->expectsOutputToContain('prueba-');

    $administrador = deLaPrueba('administrador@prueba.test');

    expect($administrador->is_active)->toBeTrue();
});

it('desactivarlos los deja sin acceso, sin borrarlos', function (): void {
    $this->artisan('pos:usuarios-prueba', ['--clave' => 'clave-de-prueba'])->assertSuccessful();

    $this->artisan('pos:usuarios-prueba', ['--desactivar' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('3 usuarios de prueba desactivados');

    $panel = Filament::getPanel('admin');

    // Si vendieron en las pruebas, sus ventas apuntan a ellos: no se borran.
    expect(User::query()->where('email', 'like', '%@prueba.test')->count())->toBe(3);

    foreach (['administrador@prueba.test', 'cajero1@prueba.test', 'cajero2@prueba.test'] as $correo) {
        expect(deLaPrueba($correo)->canAccessPanel($panel))->toBeFalse();
    }
});

it('desactivar no toca a los usuarios de verdad', function (): void {
    $duena = User::factory()->create(['email' => 'duena@tienda.hn', 'is_active' => true]);

    $this->artisan('pos:usuarios-prueba', ['--clave' => 'clave-de-prueba'])->assertSuccessful();
    $this->artisan('pos:usuarios-prueba', ['--desactivar' => true])->assertSuccessful();

    expect($duena->refresh()->is_active)->toBeTrue();
});

it('no acepta una clave corta', function (): void {
    $this->artisan('pos:usuarios-prueba', ['--clave' => 'corta'])
        ->assertFailed();

    expect(User::query()->where('email', 'like', '%@prueba.test')->count())->toBe(0);
});

it('sin los roles sembrados avisa qué correr en vez de crear usuarios sin rol', function (): void {
    Role::query()->where('name', Rol::Administrador->value)->delete();

    $this->artisan('pos:usuarios-prueba', ['--clave' => 'clave-de-prueba'])
        ->assertFailed()
        ->expectsOutputToContain('RolesDeCafeteriaSeeder');

    expect(User::query()->where('email', 'like', '%@prueba.test')->count())->toBe(0);
});
