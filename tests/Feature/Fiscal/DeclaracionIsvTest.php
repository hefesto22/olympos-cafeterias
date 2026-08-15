<?php

declare(strict_types=1);

use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Filament\Pages\DeclaracionIsvPage;
use App\Models\CajaSesion;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Fiscal\DeclaracionIsvService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| DECLARACIÓN DE ISV (§8.5 · §16)
|--------------------------------------------------------------------------
| Dos preguntas: cuánto hay que pagarle al SAR este mes, y qué se le manda al
| contador. Los números salen de los snapshots congelados al cobrar, así que
| el archivo de marzo tiene que seguir diciendo lo mismo si se exporta en
| diciembre.
|
| La trampa que estos tests vigilan: mezclar exento con gravado, contar las
| anuladas, o medir el margen fiscal sobre el total en vez de sobre la base.
*/

function venderConTasa(string $precio, string $tasa, ?CajaSesion $sesion = null): void
{
    $sesion ??= turnoAbierto();

    $variante = Variante::create([
        'producto_id'         => unaVariante()->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => Str::random(6),
        'precio_venta'        => $precio,
        'costo'               => '10.0000',
        'tasa_isv'            => $tasa,
        'controla_existencia' => false,
        'activo'              => true,
    ]);

    $linea = new LineaDeVenta(
        varianteId: $variante->id,
        descripcion: 'Producto al '.$tasa,
        cantidad: '1',
        precioUnitario: $precio,
        tasaIsv: $tasa,
        costoUnitario: '10.0000',
    );

    cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [$linea],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $precio)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

function laDeclaracion(): DeclaracionIsvService
{
    return app(DeclaracionIsvService::class);
}

/**
 * @return Testable<DeclaracionIsvPage>
 */
function laPantallaDeIsv(): Testable
{
    return Livewire::test(DeclaracionIsvPage::class);
}

/**
 * @return array{0: int, 1: int}
 */
function elMes(): array
{
    $hoy = Carbon::today();

    return [(int) $hoy->format('Y'), (int) $hoy->format('n')];
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');

    $this->actingAs(elCajero());
    $this->withoutVite();
});

// ── El cálculo ────────────────────────────────────────────────────────────

it('separa el gravado por tasa en vez de mezclarlo todo', function (): void {
    $sesion = turnoAbierto();

    // 115 al 15 % → base 100, isv 15.
    venderConTasa('115.00', '0.1500', $sesion);
    // 118 al 18 % (alcohol y tabaco) → base 100, isv 18.
    venderConTasa('118.00', '0.1800', $sesion);

    [$anio, $mes] = elMes();
    $d = laDeclaracion()->paraMes($anio, $mes);

    // La declaración los pide separados: fusionarlos en un solo "gravado"
    // obliga al contador a rehacer la cuenta a mano.
    expect($d['porTasa'])->toHaveCount(2)
        ->and($d['porTasa'][0]['porcentaje'])->toBe('15 %')
        ->and($d['porTasa'][0]['base'])->toBe('100.00')
        ->and($d['porTasa'][0]['isv'])->toBe('15.00')
        ->and($d['porTasa'][1]['porcentaje'])->toBe('18 %')
        ->and($d['porTasa'][1]['isv'])->toBe('18.00')
        ->and($d['gravado'])->toBe('200.00')
        ->and($d['isvDebito'])->toBe('33.00')
        ->and($d['aPagar'])->toBe('33.00');
});

it('cuenta lo exento por su TOTAL y fuera del gravado', function (): void {
    $sesion = turnoAbierto();

    venderConTasa('115.00', '0.1500', $sesion);
    venderConTasa('80.00', '0.0000', $sesion);

    [$anio, $mes] = elMes();
    $d = laDeclaracion()->paraMes($anio, $mes);

    // En una línea sin ISV base y total son el mismo número; mezclarla con lo
    // gravado descuadra la declaración.
    expect($d['exento'])->toBe('80.00')
        ->and($d['gravado'])->toBe('100.00')
        ->and($d['isvDebito'])->toBe('15.00')
        ->and($d['total'])->toBe('195.00');
});

it('no cuenta las anuladas en el ISV, pero las informa', function (): void {
    $sesion = turnoAbierto();

    venderConTasa('115.00', '0.1500', $sesion);
    venderConTasa('230.00', '0.1500', $sesion);

    $anulada = Venta::query()->latest('id')->firstOrFail();
    cobrador()->anular($anulada, elCajero(), 'La clienta se arrepintió');

    [$anio, $mes] = elMes();
    $d = laDeclaracion()->paraMes($anio, $mes);

    expect($d['ventas'])->toBe(1)
        ->and($d['isvDebito'])->toBe('15.00')
        // Un hueco en la numeración hay que justificarlo ante el SAR.
        ->and($d['anuladas'])->toBe(1)
        ->and($d['totalAnulado'])->toBe('230.00');
});

it('separa lo facturado con CAI del ticket interno', function (): void {
    $sesion = turnoAbierto();

    venderConTasa('115.00', '0.1500', $sesion);

    [$anio, $mes] = elMes();
    $d = laDeclaracion()->paraMes($anio, $mes);

    // Solo lo facturado le da crédito fiscal a la clienta: el contador
    // necesita ver los dos por separado.
    expect($d['ticketInterno'])->toBe('115.00')
        ->and($d['facturado'])->toBe('0.00');
});

it('un mes sin ventas devuelve ceros y no revienta', function (): void {
    $d = laDeclaracion()->paraMes(2020, 1);

    expect($d['ventas'])->toBe(0)
        ->and($d['gravado'])->toBe('0.00')
        ->and($d['exento'])->toBe('0.00')
        ->and($d['aPagar'])->toBe('0.00')
        ->and($d['porTasa'])->toBe([]);
});

it('el ISV crédito va explícito en cero, no escondido', function (): void {
    [$anio, $mes] = elMes();
    $d = laDeclaracion()->paraMes($anio, $mes);

    // Todavía no hay módulo de compras. Omitir la línea le haría creer al
    // contador que el dato ya está considerado.
    expect($d)->toHaveKey('isvCredito')
        ->and($d['isvCredito'])->toBe('0.00');
});

// ── El libro de ventas ────────────────────────────────────────────────────

it('el libro trae una fila por documento, anuladas incluidas', function (): void {
    $sesion = turnoAbierto();

    venderConTasa('115.00', '0.1500', $sesion);
    venderConTasa('80.00', '0.0000', $sesion);

    $anulada = Venta::query()->latest('id')->firstOrFail();
    cobrador()->anular($anulada, elCajero(), 'Se equivocó de bebida');

    [$anio, $mes] = elMes();
    $filas = laDeclaracion()->libroDeVentas($anio, $mes);

    expect($filas)->toHaveCount(2)
        ->and($filas[0]['ticket'])->toBe('PRINCIPAL-000001')
        ->and($filas[0]['gravado'])->toBe('100.00')
        ->and($filas[0]['isv'])->toBe('15.00');

    // La anulada sigue en el libro con su número, en cero y con el motivo.
    expect($filas[1]['estado'])->toBe('Anulada')
        ->and($filas[1]['total'])->toBe('0.00')
        ->and($filas[1]['exento'])->toBe('0.00')
        ->and($filas[1]['motivo'])->toBe('Se equivocó de bebida');
});

it('el libro va ordenado por número, para que un hueco salte a la vista', function (): void {
    $sesion = turnoAbierto();

    venderConTasa('50.00', '0.1500', $sesion);
    venderConTasa('60.00', '0.1500', $sesion);
    venderConTasa('70.00', '0.1500', $sesion);

    [$anio, $mes] = elMes();
    $numeros = collect(laDeclaracion()->libroDeVentas($anio, $mes))->pluck('ticket')->all();

    expect($numeros)->toBe([
        'PRINCIPAL-000001',
        'PRINCIPAL-000002',
        'PRINCIPAL-000003',
    ]);
});

it('el libro usa los snapshots: cambiar el precio hoy no reescribe marzo', function (): void {
    $sesion = turnoAbierto();

    venderConTasa('115.00', '0.1500', $sesion);

    $venta = Venta::query()->firstOrFail();
    $venta->lineas()->firstOrFail()->variante->update(['precio_venta' => '999.00']);

    [$anio, $mes] = elMes();
    $filas = laDeclaracion()->libroDeVentas($anio, $mes);

    expect($filas[0]['total'])->toBe('115.00');
});

// ── La pantalla ───────────────────────────────────────────────────────────

it('arranca en el mes en curso y lo avisa', function (): void {
    $pantalla = laPantallaDeIsv();
    $pantalla->assertOk();

    $hoy = Carbon::today();

    $pantalla->assertSet('anio', (int) $hoy->format('Y'))
        ->assertSet('mes', (int) $hoy->format('n'))
        ->assertSee('Este mes todavía no termina');
});

it('navega al mes anterior', function (): void {
    $pantalla = laPantallaDeIsv()->call('mesAnterior');

    $anterior = Carbon::today()->startOfMonth()->subMonth();

    $pantalla->assertSet('anio', (int) $anterior->format('Y'))
        ->assertSet('mes', (int) $anterior->format('n'));
});

it('no navega al futuro: un mes que no empezó no tiene nada que declarar', function (): void {
    $hoy = Carbon::today();

    laPantallaDeIsv()
        ->call('mesSiguiente')
        ->assertSet('anio', (int) $hoy->format('Y'))
        ->assertSet('mes', (int) $hoy->format('n'));
});

it('muestra el ISV a pagar del período', function (): void {
    $sesion = turnoAbierto();
    venderConTasa('115.00', '0.1500', $sesion);

    laPantallaDeIsv()
        ->assertOk()
        ->assertSee('ISV a pagar')
        ->assertSee('L 15.00');
});

it('exporta el Excel para el contador', function (): void {
    $sesion = turnoAbierto();
    venderConTasa('115.00', '0.1500', $sesion);

    $hoy = Carbon::today();
    $esperado = sprintf('isv-%s-%s.xlsx', $hoy->format('Y'), $hoy->format('m'));

    $respuesta = laPantallaDeIsv()->call('exportar');

    $respuesta->assertFileDownloaded($esperado);
});
