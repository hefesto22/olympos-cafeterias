<?php

declare(strict_types=1);

use App\Domain\Exceptions\NegocioException;
use App\Enums\ModoVenta;
use App\Enums\Rol;
use App\Filament\Pages\TipoDeNegocioPage;
use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Models\ConfiguracionSistema;
use App\Models\TipoProducto;
use App\Models\User;
use App\Services\Configuracion\CambiarNegocioService;
use App\Support\Negocio;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| CAMBIAR EL TIPO DE NEGOCIO DESDE EL PANEL (13-oct-2026)
|--------------------------------------------------------------------------
| "El admin debería poder cambiarlo desde el panel si quisiera y no desde
| terminal." Lo elegido se guarda en `configuracion_sistema` y manda sobre
| POS_NEGOCIO; el .env queda como valor de arranque. Solo super_admin.
*/

function cambiarNegocioA(string $clave, bool $configurarTiendas = true): Negocio
{
    return app(CambiarNegocioService::class)->cambiar($clave, $configurarTiendas);
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
});

it('lo elegido en el panel manda sobre POS_NEGOCIO', function (): void {
    config(['pos.negocio' => 'cafeteria']);

    cambiarNegocioA('abarroteria');

    expect(Negocio::actual()->clave())->toBe('abarroteria')
        ->and(ConfiguracionSistema::query()->value('negocio'))->toBe('abarroteria');
});

it('mientras nadie elija, manda el .env', function (): void {
    config(['pos.negocio' => 'abarroteria']);

    expect(ConfiguracionSistema::query()->count())->toBe(0)
        ->and(Negocio::actual()->clave())->toBe('abarroteria');
});

it('cambiar siembra el perfil y deja la tienda con los valores del negocio', function (): void {
    cambiarNegocioA('abarroteria');

    $tienda = laTienda();

    expect(TipoProducto::where('slug', 'granel')->exists())->toBeTrue()
        ->and($tienda->modo_venta)->toBe(ModoVenta::Escaner)
        ->and($tienda->factura_a_pedido)->toBeTrue()
        ->and($tienda->permitir_existencia_negativa)->toBeFalse(); // 5-dic-2026: no vende lo que no hay
});

it('sin configurar tiendas, respeta lo que la dueña ajustó a mano', function (): void {
    laTienda()->update(['modo_venta' => ModoVenta::Menu, 'factura_a_pedido' => false]);

    cambiarNegocioA('abarroteria', configurarTiendas: false);

    $tienda = laTienda();

    expect(Negocio::actual()->clave())->toBe('abarroteria')
        ->and($tienda->modo_venta)->toBe(ModoVenta::Menu)
        ->and($tienda->factura_a_pedido)->toBeFalse();
});

it('ida y vuelta: los perfiles se suman una vez, no se duplican ni se borran', function (): void {
    cambiarNegocioA('abarroteria');
    cambiarNegocioA('cafeteria');
    $despuesDeUnaVuelta = TipoProducto::query()->count();

    cambiarNegocioA('abarroteria');
    cambiarNegocioA('cafeteria');

    expect(TipoProducto::query()->count())->toBe($despuesDeUnaVuelta)
        ->and(TipoProducto::where('slug', 'granel')->exists())->toBeTrue()
        ->and(TipoProducto::where('slug', 'bebida-caliente')->exists())->toBeTrue()
        ->and(ConfiguracionSistema::query()->count())->toBe(1);
});

it('un negocio que no existe no guarda nada', function (): void {
    expect(fn () => cambiarNegocioA('ferreteria'))->toThrow(NegocioException::class, 'Opciones: cafeteria, abarroteria');

    expect(ConfiguracionSistema::query()->count())->toBe(0);
});

it('el menú del panel sigue al negocio elegido', function (): void {
    cambiarNegocioA('abarroteria');
    expect(ExistenciaResource::shouldRegisterNavigation())->toBeTrue();

    cambiarNegocioA('cafeteria');
    expect(ExistenciaResource::shouldRegisterNavigation())->toBeFalse();
});

it('pos:instalar con el negocio como argumento también lo deja guardado', function (): void {
    $this->artisan('pos:instalar', ['negocio' => 'abarroteria'])
        ->expectsOutputToContain('Negocio: Abarrotería')
        ->assertSuccessful();

    expect(ConfiguracionSistema::query()->value('negocio'))->toBe('abarroteria')
        ->and(laTienda()->modo_venta)->toBe(ModoVenta::Escaner);
});

it('pos:instalar sin argumento repite el negocio ya elegido, no el del .env', function (): void {
    config(['pos.negocio' => 'cafeteria']);
    cambiarNegocioA('abarroteria');

    laTienda()->update(['modo_venta' => ModoVenta::Menu]);

    $this->artisan('pos:instalar')->assertSuccessful();

    expect(laTienda()->modo_venta)->toBe(ModoVenta::Escaner);
});

describe('la página del panel', function (): void {
    beforeEach(function (): void {
        Filament::setCurrentPanel('admin');
    });

    it('muestra los dos negocios y marca el que está en uso', function (): void {
        $this->actingAs(elCajero());

        Livewire::test(TipoDeNegocioPage::class)
            ->assertOk()
            ->assertSee('Cafetería')
            ->assertSee('Abarrotería')
            ->assertSee('En uso');
    });

    it('el super_admin cambia el negocio desde el panel', function (): void {
        $this->actingAs(elCajero());

        Livewire::test(TipoDeNegocioPage::class)
            ->callAction('usar', data: ['configurar_tiendas' => true], arguments: ['negocio' => 'abarroteria'])
            ->assertHasNoActionErrors()
            ->assertRedirect(TipoDeNegocioPage::getUrl());

        expect(Negocio::actual()->clave())->toBe('abarroteria')
            ->and(laTienda()->modo_venta)->toBe(ModoVenta::Escaner);
    });

    it('apagando el interruptor, las tiendas quedan como estaban', function (): void {
        $this->actingAs(elCajero());

        Livewire::test(TipoDeNegocioPage::class)
            ->callAction('usar', data: ['configurar_tiendas' => false], arguments: ['negocio' => 'abarroteria'])
            ->assertHasNoActionErrors();

        expect(Negocio::actual()->clave())->toBe('abarroteria')
            ->and(laTienda()->modo_venta)->toBe(ModoVenta::Menu);
    });

    it('la dueña no entra: cambiar el negocio es solo de super_admin', function (): void {
        $duena = User::factory()->create();
        $duena->assignRole(Role::firstOrCreate(['name' => Rol::Duena->value, 'guard_name' => 'web']));

        $this->actingAs($duena);

        expect(TipoDeNegocioPage::canAccess())->toBeFalse();

        $this->get(TipoDeNegocioPage::getUrl())->assertForbidden();
    });
});

it('Shield no le genera permiso a la página: no se puede regalar desde la UI de roles', function (): void {
    expect(config('filament-shield.pages.exclude'))->toContain(TipoDeNegocioPage::class);
});
