<?php

declare(strict_types=1);

use App\Domain\Exceptions\VentaException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Models\Cai;
use App\Models\Venta;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| FACTURA DE MÁS DE L 10,000: RTN O IDENTIDAD (5-dic-2026)
|--------------------------------------------------------------------------
| "Si es arriba de 10,000 no deja facturar sin RTN; en caso de que no tenga
| RTN, que aparezca DNI". Con recibo no aplica: no es documento fiscal.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
    $this->withoutVite();

    laTienda()->update(['cai_activo' => true]);
    Cai::create([
        'tienda_id'            => laTienda()->id,
        'codigo'               => 'A1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-01',
        'establecimiento'      => '000',
        'punto_emision'        => '001',
        'tipo_documento'       => '01',
        'rango_desde'          => 1,
        'rango_hasta'          => 100,
        'ultimo_emitido'       => 0,
        'fecha_limite_emision' => Carbon::today()->addMonths(6)->toDateString(),
        'activo'               => true,
    ]);
});

function cobrarFactura(string $precio, ?string $dni = null, ?string $nombre = null): Venta
{
    return cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante($precio))],
        pagos: [new PagoDeVenta(FormaPago::Tarjeta, $precio)],
        idempotencyKey: Str::uuid()->toString(),
        nombreCliente: $nombre,
        dniCliente: $dni,
    );
}

it('una factura de más de L 10,000 a consumidor final no se cobra', function (): void {
    expect(fn () => cobrarFactura('10000.01'))->toThrow(VentaException::class, 'consumidor final');

    expect(Venta::query()->count())->toBe(0)
        ->and(Cai::query()->firstOrFail()->ultimo_emitido)->toBe(0);
});

it('L 10,000 exactos todavía sale a consumidor final', function (): void {
    expect(cobrarFactura('10000.00')->cliente_nombre)->toBeNull();
});

it('con identidad sale, y el DNI queda copiado en la venta', function (): void {
    $venta = cobrarFactura('12500.00', dni: '0801199012345', nombre: 'María López');

    expect($venta->cliente_dni)->toBe('0801199012345')
        ->and($venta->cliente_nombre)->toBe('María López')
        ->and($venta->cliente_rtn)->toBeNull()
        ->and($venta->numero_fiscal)->not->toBeNull();
});

it('en la pantalla, con más de L 10,000 el cobro arranca pidiendo RTN y no deja consumidor final', function (): void {
    turnoAbierto();
    $variante = unaVariante('11000.00');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->assertSet('tipoCliente', 'rtn')
        ->assertSee('lleva RTN o identidad')
        ->call('elegirTipoCliente', 'final')
        ->assertSet('tipoCliente', 'rtn')
        ->call('elegirTipoCliente', 'dni')
        ->set('clienteDni', '0801-1990-123')
        ->set('clienteNombre', 'María López')
        ->call('elegirFormaPago', 'tarjeta')
        ->call('cobrar')
        ->assertSet('errorCliente', 'La identidad son 13 dígitos. Ejemplo: 0801-1990-12345')
        ->set('clienteDni', '0801-1990-12345')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    expect(Venta::query()->firstOrFail()->cliente_dni)->toBe('0801199012345');
});

it('el ticket imprime la identidad con guiones', function (): void {
    $venta = cobrarFactura('12500.00', dni: '0801199012345', nombre: 'María López');

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('Identidad: 0801-1990-12345');
});

it('la base no acepta una identidad que no sean 13 dígitos (§9.C4)', function (): void {
    $venta = cobrarFactura('55.00');

    expect(fn () => DB::table('ventas')->where('id', $venta->id)->update(['cliente_dni' => '0801-1990']))
        ->toThrow(QueryException::class, 'ventas_cliente_dni_formato');
});
