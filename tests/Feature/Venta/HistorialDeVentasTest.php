<?php

declare(strict_types=1);

use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Filament\Resources\Ventas\VentaResource;
use App\Filament\Widgets\VentasDelDiaWidget;
use App\Models\CajaSesion;
use App\Models\Venta;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| HISTORIAL DE VENTAS (§8.4 · §16)
|--------------------------------------------------------------------------
| El listado tiene que contestar dos preguntas sin que nadie explique cómo se
| usa: "¿cuánto vendí hoy?" y "¿qué pasó con el ticket 47?".
|
| Y tiene que negarse a lo que no corresponde: una venta cobrada es
| append-only. No se edita, no se borra y no se crea a mano — se anula con
| motivo, y esa anulación deja rastro.
*/

/**
 * @param array<int, PagoDeVenta>|null $pagos
 */
function unaVentaDelDia(string $precio = '55.00', ?array $pagos = null, ?CajaSesion $sesion = null): Venta
{
    $sesion ??= turnoAbierto();
    $variante = unaVariante($precio);

    return cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: $pagos ?? [new PagoDeVenta(FormaPago::Efectivo, $precio)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');

    $this->actingAs(elCajero());
});

// ── El listado ────────────────────────────────────────────────────────────

it('lista las ventas del día con su número y su total', function (): void {
    $venta = unaVentaDelDia('115.00');

    Livewire::test(ListVentas::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$venta]);
});

it('arranca filtrando el día de caja de hoy', function (): void {
    $sesion = turnoAbierto();
    $deHoy = unaVentaDelDia('55.00', sesion: $sesion);

    // Una venta de la semana pasada: existe, pero no es lo que la dueña abre
    // el panel a mirar.
    $vieja = unaVentaDelDia('99.00', sesion: $sesion);
    $vieja->update(['fecha_operacion' => Carbon::today()->subDays(7)->toDateString()]);

    Livewire::test(ListVentas::class)
        ->assertCanSeeTableRecords([$deHoy])
        ->assertCanNotSeeTableRecords([$vieja]);
});

it('arranca filtrando solo lo cobrado, para que la suma signifique algo', function (): void {
    $sesion = turnoAbierto();
    $cobrada = unaVentaDelDia('55.00', sesion: $sesion);
    $anulada = unaVentaDelDia('80.00', sesion: $sesion);

    cobrador()->anular($anulada, elCajero(), 'La clienta se arrepintió');

    Livewire::test(ListVentas::class)
        ->assertCanSeeTableRecords([$cobrada])
        ->assertCanNotSeeTableRecords([$anulada->refresh()]);
});

it('deja ver las anuladas cuando se cambia el filtro', function (): void {
    $anulada = unaVentaDelDia('80.00');
    cobrador()->anular($anulada, elCajero(), 'Se equivocó de bebida');

    Livewire::test(ListVentas::class)
        ->filterTable('estado', EstadoVenta::Anulada->value)
        ->assertCanSeeTableRecords([$anulada->refresh()]);
});

// ── Anular ────────────────────────────────────────────────────────────────

it('anula desde el listado con motivo y usuario', function (): void {
    $cajero = elCajero();
    $this->actingAs($cajero);

    $venta = unaVentaDelDia('55.00');

    Livewire::test(ListVentas::class)
        ->callTableAction('anular', $venta, ['motivo' => 'La clienta se arrepintió del pedido']);

    $venta->refresh();

    expect($venta->estado)->toBe(EstadoVenta::Anulada)
        ->and($venta->motivo_anulacion)->toBe('La clienta se arrepintió del pedido')
        ->and($venta->anulada_por)->toBe($cajero->id)
        // El número queda quemado: un hueco se justifica, un repetido no.
        ->and($venta->numero)->toBe('PRINCIPAL-000001');
});

it('no anula sin motivo', function (): void {
    $venta = unaVentaDelDia('55.00');

    Livewire::test(ListVentas::class)
        ->callTableAction('anular', $venta, ['motivo' => ''])
        ->assertHasTableActionErrors(['motivo']);

    expect($venta->refresh()->estado)->toBe(EstadoVenta::Cobrada);
});

it('no ofrece anular una venta ya anulada', function (): void {
    $venta = unaVentaDelDia('55.00');
    cobrador()->anular($venta, elCajero(), 'Ya estaba anulada');

    Livewire::test(ListVentas::class)
        ->filterTable('estado', EstadoVenta::Anulada->value)
        ->assertTableActionHidden('anular', $venta->refresh());
});

// ── El detalle ────────────────────────────────────────────────────────────

it('el detalle muestra el desglose congelado al cobrar', function (): void {
    $venta = unaVentaDelDia('55.00');

    Livewire::test(ViewVenta::class, ['record' => $venta->getRouteKey()])
        ->assertOk()
        ->assertSee($venta->numero)
        ->assertSee('47.83')   // base imponible
        ->assertSee('7.17');   // isv
});

// ── Lo que el histórico NO permite (§8.4) ─────────────────────────────────

it('una venta cobrada no se edita, no se borra y no se crea a mano', function (): void {
    $venta = unaVentaDelDia('55.00');

    expect(VentaResource::canEdit($venta))->toBeFalse()
        ->and(VentaResource::canDelete($venta))->toBeFalse()
        // Crear una venta acá saltearía el correlativo, los snapshots y el
        // CAI: la única puerta que las escribe es la pantalla de venta (§11).
        ->and(VentaResource::canCreate())->toBeFalse();
});

// ── Las cifras del día ────────────────────────────────────────────────────

it('el resumen suma lo cobrado y separa efectivo de tarjeta', function (): void {
    $sesion = turnoAbierto();

    unaVentaDelDia('100.00', sesion: $sesion);
    unaVentaDelDia('200.00', [
        new PagoDeVenta(FormaPago::Tarjeta, '150.00', referencia: '4242'),
        new PagoDeVenta(FormaPago::Efectivo, '50.00'),
    ], sesion: $sesion);

    Livewire::test(VentasDelDiaWidget::class)
        ->assertOk()
        // 300.00 en total: 150.00 en efectivo y 150.00 en tarjeta.
        ->assertSee('L 300.00')
        ->assertSee('L 150.00')
        /*
         * Solo "2 ventas", sin el resto de la frase: la descripcion sigue con
         * la comparacion contra ayer, que cambia de texto segun si ayer hubo
         * ventas o no. Clavar la oracion entera hace que el test se caiga
         * cada vez que se reescribe una copy que no es lo que se esta
         * probando aca.
         */
        ->assertSee('2 ventas');
});

it('el resumen NO cuenta las anuladas', function (): void {
    $sesion = turnoAbierto();

    unaVentaDelDia('100.00', sesion: $sesion);
    $anulada = unaVentaDelDia('500.00', sesion: $sesion);
    cobrador()->anular($anulada, elCajero(), 'Cobrada por error');

    // El total tiene que ser lo que debería estar en la caja, no una suma que
    // mezcla dinero que se devolvió.
    Livewire::test(VentasDelDiaWidget::class)
        ->assertSee('L 100.00')
        ->assertDontSee('L 600.00')
        ->assertSee('1 venta anulada');
});

it('el resumen mide contra el día de caja, no contra el reloj (§7.5)', function (): void {
    $sesion = turnoAbierto();
    // La cafetería cerró a la 1 am: el turno sigue siendo el de ayer.
    $sesion->update(['fecha_operacion' => Carbon::today()->subDay()->toDateString()]);

    unaVentaDelDia('77.00', sesion: $sesion->refresh());

    // Medirlo con Carbon::today() partiría el día en dos justo antes del
    // arqueo, y los números no cuadrarían con nada.
    Livewire::test(VentasDelDiaWidget::class)
        ->assertSee('L 77.00');
});
