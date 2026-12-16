<?php

declare(strict_types=1);

use App\Enums\EstadoCajaSesion;
use App\Enums\ModoVenta;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Models\Carrito;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\CuentaEnEspera;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Caja\CerrarCajaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

/*
|--------------------------------------------------------------------------
| CUENTAS EN ESPERA (15-dic-2026)
|--------------------------------------------------------------------------
| "Que se pueda marcar como cuenta en espera y se le puedan ir agregando
| cosas." Lo de la pantalla queda a nombre de alguien (F8), la caja atiende
| a la siguiente, y la cuenta se retoma, crece y se cobra. Es de la tienda,
| no del turno: sobrevive al cierre de caja.
*/

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);

    config(['pos.negocio' => 'abarroteria']);
    // Como el súper: todo en mayúsculas.
    laTienda()->update(['modo_venta' => ModoVenta::Escaner, 'mayusculas' => true]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

function ceProducto(string $nombre, string $precio, string $codigo): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);

    return $variante;
}

it('F8 pide el nombre, guarda la cuenta y deja la caja libre', function (): void {
    $turno = turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');
    ceProducto('Arroz Progreso 1 lb', '18.00', '7421000110000');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('buscar', '7421000110000')
        ->call('abrirEspera')
        ->assertSet('poniendoEnEspera', true)
        ->set('nombreDeCuenta', '  doña   maría ')
        ->call('ponerEnEspera')
        ->assertSet('lineas', [])
        ->assertSet('poniendoEnEspera', false)
        ->assertNotified('Cuenta de DOÑA MARÍA en espera');

    $cuenta = CuentaEnEspera::query()->sole();

    expect($cuenta->nombre)->toBe('DOÑA MARÍA')
        ->and($cuenta->total)->toBe('86.00')
        ->and($cuenta->lineas)->toHaveCount(2)
        ->and(Carrito::query()->where('caja_sesion_id', $turno->id)->exists())->toBeFalse();
});

it('sin nombre no la guarda', function (): void {
    turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->set('nombreDeCuenta', '   ')
        ->call('ponerEnEspera')
        ->assertNotified()
        ->assertCount('lineas', 1);

    expect(CuentaEnEspera::query()->count())->toBe(0);
});

it('se retoma, se le agrega más y se cobra: la cuenta desaparece de la lista', function (): void {
    turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');
    ceProducto('Arroz Progreso 1 lb', '18.00', '7421000110000');

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->set('nombreDeCuenta', 'Doña María')
        ->call('ponerEnEspera');

    $cuenta = CuentaEnEspera::query()->sole();

    $caja->call('retomarCuenta', $cuenta->id)
        ->assertCount('lineas', 1)
        ->assertSet('cuentaNombre', 'DOÑA MARÍA')
        ->call('buscar', '7421000110000')
        ->assertCount('lineas', 2)
        ->call('abrirCobro')
        ->call('cobrar')
        ->assertSet('lineas', [])
        ->assertSet('cuentaNombre', null);

    expect(CuentaEnEspera::query()->count())->toBe(0)
        ->and(Venta::query()->sole()->total)->toBe('86.00');
});

it('F8 sobre una cuenta retomada la vuelve a guardar con su nombre, sin preguntar', function (): void {
    turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');
    ceProducto('Arroz Progreso 1 lb', '18.00', '7421000110000');

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->set('nombreDeCuenta', 'JUAN')
        ->call('ponerEnEspera');

    $desde = CuentaEnEspera::query()->sole()->desde;

    $caja->call('retomarCuenta', CuentaEnEspera::query()->sole()->id)
        ->call('buscar', '7421000110000')
        ->call('abrirEspera')
        ->assertSet('poniendoEnEspera', false)
        ->assertSet('lineas', []);

    $cuenta = CuentaEnEspera::query()->sole();

    expect($cuenta->nombre)->toBe('JUAN')
        ->and($cuenta->total)->toBe('86.00')
        // Sigue diciendo desde cuándo junta cosas.
        ->and($cuenta->desde->equalTo($desde))->toBeTrue();
});

it('con el mismo nombre se le agrega a la cuenta que ya estaba', function (): void {
    turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');
    ceProducto('Arroz Progreso 1 lb', '18.00', '7421000110000');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->call('ponerEnEspera', 'DOÑA MARÍA')
        ->call('buscar', '7421000110000')
        ->call('abrirEspera')
        ->call('ponerEnEspera', 'doña maría');

    $cuenta = CuentaEnEspera::query()->sole();

    expect($cuenta->lineas)->toHaveCount(2)
        ->and($cuenta->total)->toBe('86.00');
});

it('no retoma una cuenta encima de otra venta en pantalla', function (): void {
    turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');
    ceProducto('Arroz Progreso 1 lb', '18.00', '7421000110000');

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->call('ponerEnEspera', 'JUAN')
        ->call('buscar', '7421000110000')
        ->call('retomarCuenta', CuentaEnEspera::query()->sole()->id)
        ->assertNotified('Primero cobrá o poné en espera (F8) lo que está en pantalla.')
        ->assertCount('lineas', 1);

    expect(CuentaEnEspera::query()->count())->toBe(1);
});

it('la cuenta es de la tienda: sobrevive al cierre y otra cajera la cobra', function (): void {
    $turno = turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->call('ponerEnEspera', 'DOÑA MARÍA');

    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '500.00');

    $otra = User::factory()->create();
    $otra->assignRole(rolDeSuperAdmin());
    $this->actingAs($otra);
    app(AbrirCajaService::class)->abrir(laTienda(), $otra, '300.00');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('retomarCuenta', CuentaEnEspera::query()->sole()->id)
        ->assertCount('lineas', 1)
        ->call('abrirCobro')
        ->call('cobrar');

    expect(Venta::query()->sole()->cajero_id)->toBe($otra->id)
        ->and(CuentaEnEspera::query()->count())->toBe(0);
});

it('cerrar caja con una cuenta retomada en pantalla la devuelve a la lista', function (): void {
    $turno = turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->call('ponerEnEspera', 'DOÑA MARÍA');

    $caja->call('retomarCuenta', CuentaEnEspera::query()->sole()->id);

    expect(CuentaEnEspera::query()->count())->toBe(0);

    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '500.00');

    expect($turno->refresh()->estado)->toBe(EstadoCajaSesion::Cerrada)
        ->and(CuentaEnEspera::query()->sole()->nombre)->toBe('DOÑA MARÍA')
        ->and(Carrito::query()->where('caja_sesion_id', $turno->id)->exists())->toBeFalse();
});

it('recargar la página con una cuenta retomada la sigue mostrando como cuenta', function (): void {
    turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->call('ponerEnEspera', 'DOÑA MARÍA')
        ->call('retomarCuenta', CuentaEnEspera::query()->sole()->id);

    Livewire::test(PuntoDeVentaPage::class)
        ->assertCount('lineas', 1)
        ->assertSet('cuentaNombre', 'DOÑA MARÍA')
        ->assertSee('Cuenta de');
});

it('la lista se ve en la caja y borrar una cuenta queda en la bitácora', function (): void {
    turnoAbierto();
    ceProducto('Aceite Clover 750 ml', '68.00', '7421000112233');

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('abrirEspera')
        ->call('ponerEnEspera', 'DOÑA MARÍA')
        ->assertSee('Cuentas en espera')
        ->assertSee('DOÑA MARÍA')
        ->assertSee('L 68.00');

    $caja->call('descartarCuenta', CuentaEnEspera::query()->sole()->id)
        ->assertDontSee('Cuentas en espera');

    expect(CuentaEnEspera::query()->count())->toBe(0)
        ->and(data_get(Activity::query()->where('log_name', 'cuentas_en_espera')->sole()->properties, 'nombre'))->toBe('DOÑA MARÍA');
});

it('una cuenta de días atrás dice desde qué fecha', function (): void {
    expect(PuntoDeVentaPage::desdeEnTexto(Carbon::today()->subDays(2)->setTime(10, 25)))->toBe('desde el '.Carbon::today()->subDays(2)->format('d/m'))
        ->and(PuntoDeVentaPage::desdeEnTexto(Carbon::now()->setTime(10, 25)))->toBe('desde las 10:25 a. m.')
        ->and(PuntoDeVentaPage::desdeEnTexto(Carbon::now()->setTime(15, 5)))->toBe('desde las 3:05 p. m.');
});
