<?php

declare(strict_types=1);

use App\Domain\Exceptions\NegocioException;
use App\Enums\ModoVenta;
use App\Models\Categoria;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Support\Negocio;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
|--------------------------------------------------------------------------
| TIPO DE NEGOCIO DE LA INSTALACIÓN (config/pos.php · 13-oct-2026)
|--------------------------------------------------------------------------
| "Que se pueda elegir para qué negocio es el sistema." Se elige con
| POS_NEGOCIO y se instala con `php artisan pos:instalar`. Estos tests
| cuidan dos cosas: que la abarrotería quede lista para vender, y que la
| cafetería ya instalada NO cambie.
*/

it('arranca como cafetería, que es lo que el repo ya tenía instalado', function (): void {
    $negocio = Negocio::actual();

    expect($negocio->clave())->toBe('cafeteria')
        ->and($negocio->usa('modificadores'))->toBeTrue()
        ->and($negocio->usa('inventario'))->toBeFalse()
        ->and($negocio->controlaExistenciaPorDefecto())->toBeFalse()
        ->and($negocio->texto('catalogo'))->toBe('menú')
        ->and($negocio->textoTitulo('catalogo'))->toBe('Menú')
        ->and($negocio->modoVentaPorDefecto())->toBe(ModoVenta::Menu);
});

it('la abarrotería lleva inventario y gastos, y no modificadores', function (): void {
    config(['pos.negocio' => 'abarroteria']);

    $negocio = Negocio::actual();

    expect($negocio->nombre())->toBe('Abarrotería')
        ->and($negocio->usa('inventario'))->toBeTrue()
        // 5-dic-2026: en el súper los gastos vienen apagados.
        ->and($negocio->usa('gastos'))->toBeFalse()
        ->and($negocio->usa('modificadores'))->toBeFalse()
        ->and($negocio->controlaExistenciaPorDefecto())->toBeTrue()
        ->and($negocio->textoTitulo('catalogo'))->toBe('Catálogo')
        ->and($negocio->modoVentaPorDefecto())->toBe(ModoVenta::Escaner);
});

it('un POS_NEGOCIO mal escrito falla con un mensaje que dice qué poner', function (): void {
    config(['pos.negocio' => 'abarrotera']);

    expect(fn () => Negocio::actual())
        ->toThrow(NegocioException::class, 'Opciones: cafeteria, abarroteria');
});

it('preguntar por un módulo que no existe es un error, no un false silencioso', function (): void {
    // Un typo en `usa('inventaro')` devolvería false para siempre y el
    // módulo quedaría escondido sin que nadie entienda por qué.
    expect(fn () => Negocio::actual()->usa('inventaro'))->toThrow(NegocioException::class);
});

it('pos:instalar deja la abarrotería lista: perfil sembrado y tienda configurada', function (): void {
    $this->seed(TiendaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    $this->artisan('pos:instalar')->assertSuccessful();

    $tienda = Tienda::query()->firstOrFail();

    expect(TipoProducto::where('slug', 'granel')->exists())->toBeTrue()
        ->and(Categoria::where('slug', 'granos-basicos')->exists())->toBeTrue()
        ->and($tienda->modo_venta)->toBe(ModoVenta::Escaner)
        ->and($tienda->permitir_existencia_negativa)->toBeFalse() // 5-dic-2026
        ->and($tienda->factura_a_pedido)->toBeTrue()
        ->and($tienda->catalogo_activo)->toBeFalse();
});

it('pos:instalar de cafetería deja la tienda como siempre estuvo', function (): void {
    $this->seed(TiendaSeeder::class);

    $this->artisan('pos:instalar')->assertSuccessful();

    $tienda = Tienda::query()->firstOrFail();

    expect($tienda->modo_venta)->toBe(ModoVenta::Menu)
        ->and($tienda->catalogo_activo)->toBeTrue()
        ->and($tienda->catalogo_publicar_por_defecto)->toBeTrue()
        ->and($tienda->permitir_existencia_negativa)->toBeFalse()
        ->and($tienda->factura_a_pedido)->toBeFalse()
        ->and(TipoProducto::where('slug', 'bebida-caliente')->exists())->toBeTrue();
});

it('--solo-perfil siembra sin pisar lo que la dueña configuró', function (): void {
    $this->seed(TiendaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    Tienda::query()->firstOrFail()->update(['modo_venta' => ModoVenta::Menu, 'factura_a_pedido' => false]);

    $this->artisan('pos:instalar', ['--solo-perfil' => true])->assertSuccessful();

    $tienda = Tienda::query()->firstOrFail();

    expect(TipoProducto::where('slug', 'granel')->exists())->toBeTrue()
        ->and($tienda->modo_venta)->toBe(ModoVenta::Menu)
        ->and($tienda->factura_a_pedido)->toBeFalse();
});

it('pos:instalar se niega sin tiendas: primero va migrate --seed', function (): void {
    $this->artisan('pos:instalar')
        ->expectsOutputToContain('migrate --seed')
        ->assertFailed();
});

it('pos:instalar se niega con un negocio que no existe', function (): void {
    $this->seed(TiendaSeeder::class);
    config(['pos.negocio' => 'ferreteria']);

    $this->artisan('pos:instalar')
        ->expectsOutputToContain('Opciones: cafeteria, abarroteria')
        ->assertFailed();
});

it('la factura a pedido solo aplica con el CAI encendido', function (): void {
    $this->seed(TiendaSeeder::class);
    $tienda = Tienda::query()->firstOrFail();

    $tienda->update(['factura_a_pedido' => true, 'cai_activo' => false]);
    expect($tienda->eligeFacturaPorVenta())->toBeFalse();

    $tienda->update(['cai_activo' => true]);
    expect($tienda->eligeFacturaPorVenta())->toBeTrue();
});

it('una tienda nueva ya trae modo de venta en memoria, sin esperar a la base', function (): void {
    // §9.C6: el default de Postgres no llega al modelo tras create().
    $tienda = new Tienda;

    expect($tienda->modo_venta)->toBe(ModoVenta::Menu)
        ->and($tienda->factura_a_pedido)->toBeFalse();
});

it('la base rechaza un modo de venta inventado (§9.D7)', function (): void {
    $this->seed(TiendaSeeder::class);

    // Insert crudo: el cast del enum reventaría antes de llegar al CHECK (§9.C4).
    expect(fn () => DB::table('tiendas')->update(['modo_venta' => 'tarjetas']))
        ->toThrow(QueryException::class, 'tiendas_modo_venta_valido');
});
