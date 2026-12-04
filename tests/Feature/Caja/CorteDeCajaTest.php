<?php

declare(strict_types=1);

use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Filament\Resources\CajaSesiones\CajaSesionResource;
use App\Filament\Resources\CajaSesiones\Pages\ListCajaSesiones;
use App\Filament\Resources\CajaSesiones\Pages\ViewCajaSesion;
use App\Filament\Resources\CajaSesiones\RelationManagers\VentasRelationManager;
use App\Models\CajaSesion;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| CORTE DE CAJA (§8.4 · §16)
|--------------------------------------------------------------------------
| El arqueo se hacía a ciegas, se veía una vez y se perdía. Un faltante solo
| significa algo comparado contra los turnos anteriores: L 20 un martes es un
| vuelto mal dado; L 20 todos los días es otra cosa.
|
| Y el papel que se firma tiene que decir de dónde sale cada número, porque es
| lo que se compara contra el dinero físico cuando algo no cuadra.
*/

function unTurnoCerrado(string $contado = '555.00', string $precio = '55.00'): CajaSesion
{
    $sesion = turnoAbierto();          // fondo 500.00
    $variante = unaVariante($precio);

    cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $precio)],
        idempotencyKey: Str::uuid()->toString(),
    );

    return app(CerrarCajaService::class)->cerrar($sesion, elCajero(), $contado);
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');

    $this->actingAs(elCajero());
    $this->withoutVite();
});

// ── El listado ────────────────────────────────────────────────────────────

it('lista los turnos con su diferencia', function (): void {
    $sesion = unTurnoCerrado();

    Livewire::test(ListCajaSesiones::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$sesion]);
});

it('se titula «Cortes de caja», no «Cortes De Caja»', function (): void {
    Livewire::test(ListCajaSesiones::class)
        ->assertSee('Cortes de caja')
        ->assertDontSee('Cortes De Caja');
});

it('el corte lista las ventas de SU turno, sin borradores ni las de otro turno', function (): void {
    // Primero el turno de antes, ya cerrado: solo puede haber uno abierto.
    $deOtroTurno = unTurnoCerrado()->ventas()->firstOrFail();

    $sesion = turnoAbierto();
    $variante = unaVariante('55.00');

    $cobrada = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $anulada = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    );
    cobrador()->anular($anulada, elCajero(), 'Se cobró dos veces');

    $borrador = Venta::query()->create([
        'tienda_id'       => $sesion->tienda_id,
        'caja_sesion_id'  => $sesion->id,
        'fecha_operacion' => $sesion->fecha_operacion->toDateString(),
        'estado'          => EstadoVenta::Borrador,
        'cajero_id'       => elCajero()->id,
        'subtotal'        => '0.00',
        'descuento'       => '0.00',
        'base_imponible'  => '0.00',
        'isv'             => '0.00',
        'total'           => '0.00',
    ]);

    Livewire::test(VentasRelationManager::class, [
        'ownerRecord' => $sesion,
        'pageClass'   => ViewCajaSesion::class,
    ])
        ->assertOk()
        ->assertCanSeeTableRecords([$cobrada, $anulada->refresh()])
        ->assertCanNotSeeTableRecords([$borrador, $deOtroTurno]);
});

it('desde el corte se anula una venta del turno, con motivo', function (): void {
    $sesion = turnoAbierto();

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('55.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    Livewire::test(VentasRelationManager::class, [
        'ownerRecord' => $sesion,
        'pageClass'   => ViewCajaSesion::class,
    ])
        ->callTableAction('anular', $venta, ['motivo' => 'El arqueo no cuadraba: cobrada dos veces'])
        ->assertHasNoTableActionErrors();

    expect($venta->refresh()->estado)->toBe(EstadoVenta::Anulada)
        ->and($venta->motivo_anulacion)->toBe('El arqueo no cuadraba: cobrada dos veces');
});

it('el vuelto NO aparece como faltante en el arqueo', function (): void {
    /*
     * El caso de Mauricio (14-oct-2026): fondo 500, venta de 54 pagada con
     * 60, se dan 6 de vuelto. En la caja hay 554. Antes el sistema esperaba
     * 560 y marcaba L 6 de faltante.
     */
    $sesion = turnoAbierto();

    cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('54.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '60.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, elCajero(), '554.00');

    expect((string) $cerrada->total_efectivo)->toBe('54.00')
        ->and((string) $cerrada->diferencia)->toBe('0.00');
});

it('un arqueo cerrado no se edita, no se borra y no se crea a mano', function (): void {
    $sesion = unTurnoCerrado();

    // Es el respaldo de lo que se contó esa noche: se abre, se lee, se imprime.
    expect(CajaSesionResource::canEdit($sesion))->toBeFalse()
        ->and(CajaSesionResource::canDelete($sesion))->toBeFalse()
        ->and(CajaSesionResource::canCreate())->toBeFalse();
});

it('no ofrece imprimir el corte de un turno abierto', function (): void {
    $abierto = turnoAbierto();

    Livewire::test(ListCajaSesiones::class)
        ->assertTableActionHidden('imprimir', $abierto);
});

// ── El papel ──────────────────────────────────────────────────────────────

it('el corte imprime el fondo, lo esperado, lo contado y la diferencia', function (): void {
    $sesion = unTurnoCerrado();

    $this->get(route('caja.corte', $sesion))
        ->assertOk()
        ->assertSee('CORTE DE CAJA')
        ->assertSee('500.00')   // fondo inicial
        ->assertSee('55.00')    // ventas en efectivo
        ->assertSee('555.00')   // esperado y contado
        ->assertSee('CUADRÓ');
});

it('nombra el faltante y el sobrante con la palabra, no solo con el signo', function (): void {
    // Un "-20.00" solo, a las once de la noche, se lee mal.
    $faltante = unTurnoCerrado(contado: '535.00');

    $this->get(route('caja.corte', $faltante))
        ->assertOk()
        ->assertSee('FALTANTE')
        ->assertSee('-20.00');

    $sobrante = unTurnoCerrado(contado: '575.00');

    $this->get(route('caja.corte', $sobrante))
        ->assertOk()
        ->assertSee('SOBRANTE')
        ->assertSee('20.00');
});

it('desglosa las formas de pago del turno', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('200.00');

    cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [
            new PagoDeVenta(FormaPago::Tarjeta, '120.00', referencia: '4242'),
            new PagoDeVenta(FormaPago::Transferencia, '30.00', referencia: 'BAC-1'),
            new PagoDeVenta(FormaPago::Efectivo, '50.00'),
        ],
        idempotencyKey: Str::uuid()->toString(),
    );

    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, elCajero(), '550.00');

    $this->get(route('caja.corte', $cerrada))
        ->assertOk()
        ->assertSee('Tarjeta')
        ->assertSee('120.00')
        ->assertSee('Transferencia')
        ->assertSee('30.00')
        // El arqueo de efectivo solo cuenta el efectivo: 500 de fondo + 50.
        ->assertSee('550.00');
});

it('el corte muestra las anuladas aunque no sumen', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('80.00');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '80.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    cobrador()->anular($venta, elCajero(), 'La clienta se arrepintió');

    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, elCajero(), '500.00');

    // Un turno con anulaciones es una conversación que hay que tener.
    $this->get(route('caja.corte', $cerrada))
        ->assertOk()
        ->assertSee('Anuladas')
        // Y el dinero devuelto NO entra al arqueo: esperado = solo el fondo.
        ->assertSee('CUADRÓ');
});

it('imprime las notas del cierre cuando las hay', function (): void {
    $sesion = turnoAbierto();
    $cerrada = app(CerrarCajaService::class)
        ->cerrar($sesion, elCajero(), '480.00', 'Se pagó el pan del día de la caja');

    $this->get(route('caja.corte', $cerrada))
        ->assertOk()
        ->assertSee('Se pagó el pan del día de la caja');
});

it('usa el ancho de papel de la tienda, igual que el ticket (§8.7 #9)', function (): void {
    $sesion = unTurnoCerrado();

    $sesion->tienda->update(['ancho_ticket' => 58]);
    $this->get(route('caja.corte', $sesion))->assertSee('size: 58mm auto', false);

    $sesion->tienda->update(['ancho_ticket' => 80]);
    $this->get(route('caja.corte', $sesion))->assertSee('size: 80mm auto', false);
});

// ── Lo que NO se imprime ──────────────────────────────────────────────────

it('no imprime el corte de un turno abierto', function (): void {
    $abierto = turnoAbierto();

    /*
     * Imprimirlo a media mañana daría un papel con "Contado 0.00" que después
     * nadie sabe interpretar — y peor, adelantaría el esperado, que es
     * justamente lo que el cierre a ciegas evita mostrar antes de contar.
     */
    $this->get(route('caja.corte', $abierto))->assertNotFound();
});

it('exige estar autenticado', function (): void {
    $sesion = unTurnoCerrado();

    auth()->logout();

    $this->get(route('caja.corte', $sesion))->assertRedirect();
});
