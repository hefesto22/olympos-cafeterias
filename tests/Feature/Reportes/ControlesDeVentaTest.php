<?php

declare(strict_types=1);

use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Filament\Pages\ReportesPage;
use App\Models\CajaSesion;
use App\Models\User;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Reportes\ReporteDeMenuService;
use App\Support\Dinero;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| REPORTES: DESCUENTOS, ANULADAS, POR CAJERA Y POR GANANCIA (3-dic-2026)
|--------------------------------------------------------------------------
| "Reportes de ventas, ganancias, descuentos y anulaciones". Lo que NO entró
| a la caja es lo primero que la dueña revisa cuando el día no cuadra.
*/

function cajeraLlamada(string $nombre): User
{
    $cajera = User::factory()->create(['name' => $nombre]);
    $cajera->assignRole(rolDeSuperAdmin());

    return $cajera;
}

function cajeraConTurno(string $nombre): CajaSesion
{
    return app(AbrirCajaService::class)->abrir(laTienda(), cajeraLlamada($nombre), '500.00');
}

/**
 * Cobra una venta de una línea con el descuento de línea dado.
 */
function cobrarCon(CajaSesion $turno, Variante $variante, string $cantidad = '1', string $descuento = '0', string $descripcion = 'Producto', ?User $cajera = null): Venta
{
    $linea = new LineaDeVenta(
        varianteId: $variante->id,
        descripcion: $descripcion,
        cantidad: $cantidad,
        precioUnitario: (string) $variante->precio_venta,
        tasaIsv: (string) $variante->tasa_isv,
        costoUnitario: (string) $variante->costo,
        descuento: $descuento,
    );

    $total = Dinero::redondear(Dinero::restar(Dinero::multiplicar($variante->precio_venta, $cantidad), $descuento));

    return cobrador()->cobrar(
        sesion: $turno,
        cajero: $cajera ?? $turno->usuario,
        lineas: [$linea],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $total)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

function hoyEs(): string
{
    return Carbon::today()->toDateString();
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');

    $this->actingAs(elCajero());
    $this->withoutVite();
});

it('suma los descuentos de las líneas y cuenta cuántas ventas los llevaron', function (): void {
    $turno = cajeraConTurno('Ana');
    $latte = unaVariante('100.00', '30.0000');

    cobrarCon($turno, $latte, descuento: '10.00');
    cobrarCon($turno, $latte, '2', descuento: '5.50');
    cobrarCon($turno, $latte);

    $controles = app(ReporteDeMenuService::class)->controles(hoyEs(), hoyEs());

    expect($controles['descuentos'])->toBe('15.50')
        ->and($controles['conDescuento'])->toBe(2)
        ->and($controles['anuladas'])->toBe(0)
        ->and($controles['anulado'])->toBe('0.00');
});

it('cuenta las anuladas aparte y con quién la cobró, quién la anuló y por qué', function (): void {
    $turno = cajeraConTurno('Ana');
    $latte = unaVariante('100.00', '30.0000');

    cobrarCon($turno, $latte);
    $anulada = cobrarCon($turno, $latte, '2');

    $duena = User::factory()->create(['name' => 'Doña Rosa']);
    cobrador()->anular($anulada, $duena, 'La clienta no llevó nada');

    $reporte = app(ReporteDeMenuService::class);
    $controles = $reporte->controles(hoyEs(), hoyEs());
    $lista = $reporte->anuladas(hoyEs(), hoyEs());

    expect($controles['anuladas'])->toBe(1)
        ->and($controles['anulado'])->toBe('200.00')
        ->and($lista)->toHaveCount(1)
        ->and($lista[0]['numero'])->toBe($anulada->numero)
        ->and($lista[0]['total'])->toBe('200.00')
        ->and($lista[0]['cajero'])->toBe('Ana')
        ->and($lista[0]['anulo'])->toBe('Doña Rosa')
        ->and($lista[0]['motivo'])->toBe('La clienta no llevó nada');
});

it('separa por cajera lo cobrado, lo descontado y lo anulado', function (): void {
    // Una sola caja por tienda: las dos cobran en el mismo turno.
    $turno = cajeraConTurno('Ana');
    $ana = $turno->usuario;
    $luisa = cajeraLlamada('Luisa');
    $latte = unaVariante('100.00', '30.0000');

    cobrarCon($turno, $latte, descuento: '10.00', cajera: $ana);            // 90.00
    cobrarCon($turno, $latte, cajera: $ana);                                 // 100.00
    $anulada = cobrarCon($turno, $latte, '3', cajera: $luisa);               // 300.00 anulada
    cobrarCon($turno, $latte, cajera: $luisa);                               // 100.00
    cobrador()->anular($anulada, elCajero(), 'Cobró de más');

    $filas = collect(app(ReporteDeMenuService::class)->porCajero(hoyEs(), hoyEs()))->keyBy('cajero');

    expect($filas['Ana'])->toBe([
        'cajero'     => 'Ana',
        'ventas'     => 2,
        'total'      => '190.00',
        'descuentos' => '10.00',
        'anuladas'   => 0,
        'anulado'    => '0.00',
    ])->and($filas['Luisa'])->toBe([
        'cajero'     => 'Luisa',
        'ventas'     => 1,
        'total'      => '100.00',
        'descuentos' => '0.00',
        'anuladas'   => 1,
        'anulado'    => '300.00',
    ]);
});

it('lo más vendido se puede ordenar por lo que dejó, no solo por unidades', function (): void {
    $turno = cajeraConTurno('Ana');
    // El azúcar sale mucho y casi no deja; el aceite sale poco y deja más.
    $azucar = unaVariante('11.50', '9.5000');    // base 10.00 → deja 0.50 c/u
    $aceite = unaVariante('115.00', '60.0000');  // base 100.00 → deja 40.00 c/u

    cobrarCon($turno, $azucar, '10', descripcion: 'Azúcar 1 lb');
    cobrarCon($turno, $aceite, '1', descripcion: 'Aceite 1 L');

    $reporte = app(ReporteDeMenuService::class);

    expect($reporte->masVendidos(hoyEs(), hoyEs())[0]['descripcion'])->toBe('Azúcar 1 lb')
        ->and($reporte->masVendidos(hoyEs(), hoyEs(), orden: 'margen')[0]['descripcion'])->toBe('Aceite 1 L');
});

it('la pantalla muestra descuentos, cajeras y anuladas, y cambia el orden', function (): void {
    $turno = cajeraConTurno('Ana');
    $latte = unaVariante('100.00', '30.0000');

    cobrarCon($turno, $latte, descuento: '10.00');
    $anulada = cobrarCon($turno, $latte);
    cobrador()->anular($anulada, elCajero(), 'Venta de prueba');

    Livewire::test(ReportesPage::class)
        ->assertSee('Descuentos dados')
        ->assertSee('Por cajera')
        ->assertSee('Ana')
        ->assertSee('Venta de prueba')
        ->call('ordenarPor', 'margen')
        ->assertSet('orden', 'margen')
        ->call('ordenarPor', 'cualquier cosa')
        ->assertSet('orden', 'unidades');
});
