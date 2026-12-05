<?php

declare(strict_types=1);
use App\Domain\ValueObjects\Monto;
use App\Domain\Venta\LineaDeVenta;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Caja\AbrirCajaService;
use App\Services\Venta\CobrarVentaService;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Pest\Expectation;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
| Asigna a qué TestCase apunta cada carpeta. Feature usa el TestCase
| que corre con RefreshDatabase + Laravel app boot. Unit usa el base
| (sin DB) — más rápido, ideal para Value Objects y lógica pura.
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)
    ->in('Feature/Filament');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
| Custom expectations específicas del dominio Olympo.
*/

expect()->extend('toBeMonto', function (float $valor, string $moneda = 'HNL'): Expectation {
    /** @var Monto $monto */
    $monto = $this->value;

    expect($monto)->toBeInstanceOf(Monto::class);
    expect($monto->valor)->toBe($valor);
    expect($monto->moneda)->toBe($moneda);

    return $this;
});

expect()->extend('toBeValidRTN', function (): Expectation {
    expect((string) $this->value)->toMatch('/^\d{14}$/');

    return $this;
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
*/

function actingAsAdmin(): User
{
    /** @var User $user */
    $user = User::factory()->create([
        'is_active' => true,
    ]);

    test()->actingAs($user);

    return $user;
}

/*
|--------------------------------------------------------------------------
| Escenarios de venta
|--------------------------------------------------------------------------
| Armar una venta cobrable pide cuatro piezas: tienda, cajero, turno abierto
| y algo que vender. Cada test que toca dinero las necesita, así que viven
| acá y no dentro de un archivo de test.
|
| POR QUÉ ACÁ: Pest NO comparte las funciones declaradas en un archivo de
| test con los demás archivos, ni siquiera del mismo directorio. Declararlas
| en CobrarVentaTest.php hacía que TicketTest.php reventara con
| "Call to undefined function turnoAbierto()". Pest.php sí se carga una vez
| para toda la suite: es el único lugar donde un helper compartido funciona
| sin tocar el autoload de Composer.
*/

function laTienda(): Tienda
{
    return Tienda::query()->firstOrFail();
}

/**
 * El usuario con el que corren casi todos los tests.
 *
 * Lleva `super_admin`, que pasa por Gate y no por permisos sincronizados. La
 * razón es de diseño de la suite: un test de la calculadora de ISV o del
 * arqueo de caja NO debería fallar porque falta un permiso — ahí se está
 * probando el dinero, no la autorización.
 *
 * Quién ve qué se prueba aparte, en RolesDeCafeteriaTest, con roles reales
 * de cajera y dueña. Mezclarlo acá haría que un permiso mal asignado rompiera
 * setenta tests que no hablan de permisos, y que uno de permisos pasara en
 * verde por accidente.
 */
/**
 * La misma persona durante todo el test (5-dic-2026): desde que cada quien
 * cobra en SU turno, quien abre la caja y quien usa la pantalla tienen que ser
 * la misma. Se busca en la base y no en una variable estática: con
 * RefreshDatabase cada test arranca sin nadie (§9.C8).
 */
function elCajero(): User
{
    $existente = User::query()->where('email', 'cajero.de.prueba@olympo.test')->first();

    if ($existente instanceof User) {
        return $existente;
    }

    $usuario = User::factory()->create(['email' => 'cajero.de.prueba@olympo.test']);
    $usuario->assignRole(rolDeSuperAdmin());

    return $usuario;
}

function rolDeSuperAdmin(): Role
{
    return Role::firstOrCreate(
        ['name' => Utils::getSuperAdminName()],
        ['guard_name' => 'web'],
    );
}

function turnoAbierto(): CajaSesion
{
    // Los correlativos ya los dejó configurados TiendaSeeder: instalar una
    // tienda tiene que dejarla lista para vender. El test verifica el número
    // que produce una instalación REAL, no uno inventado acá.
    return app(AbrirCajaService::class)->abrir(laTienda(), elCajero(), '500.00');
}

function unaVariante(string $precio = '55.00', string $costo = '15.0000'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'bebida-caliente')->firstOrFail()->id,
        'categoria_id'     => Categoria::firstOrFail()->id,
        'unidad_id'        => Unidad::firstOrFail()->id,
        'nombre'           => 'Latte '.Str::random(4),
        'slug'             => Str::slug('latte-'.Str::random(6)),
        'activo'           => true,
    ]);

    return Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => $costo,
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
    ]);
}

/**
 * @param array<int, array{nombre: string, precio_extra: string}> $modificadores
 */
function lineaDe(Variante $v, string $cantidad = '1', array $modificadores = []): LineaDeVenta
{
    return new LineaDeVenta(
        varianteId: $v->id,
        descripcion: 'Latte 12 oz',
        cantidad: $cantidad,
        precioUnitario: (string) $v->precio_venta,
        tasaIsv: (string) $v->tasa_isv,
        costoUnitario: (string) $v->costo,
        modificadores: $modificadores,
    );
}

function cobrador(): CobrarVentaService
{
    return app(CobrarVentaService::class);
}
