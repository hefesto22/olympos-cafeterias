<?php

declare(strict_types=1);

use App\Domain\Exceptions\CreditoException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaAbono;
use App\Enums\FormaPago;
use App\Enums\TipoMovimientoCredito;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\Creditos\Pages\ListCreditos;
use App\Filament\Resources\Creditos\Pages\ViewCredito;
use App\Models\AbonoCredito;
use App\Models\CajaSesion;
use App\Models\Cliente;
use App\Models\MovimientoCredito;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use App\Services\Credito\CreditoService;
use App\Services\Venta\DevolverVentaService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| VENTA AL CRÉDITO (FIADO) Y ABONOS (5-dic-2026)
|--------------------------------------------------------------------------
| "Que en clientes esté crédito; cuando se le da fiado al cliente, que tenga
| para abonos." Para fiar: el nombre (16-dic-2026: la identidad es opcional). La cajera fía sin
| límite. Lo fiado no entra a la caja; el abono en efectivo sí, por
| transferencia o depósito solo se registra.
*/

const DNI_MARIA = '0801199012345';

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

/**
 * @param array<int, PagoDeVenta> $pagos
 */
function fiar(CajaSesion $turno, string $precio, array $pagos, ?string $dni = DNI_MARIA, ?string $nombre = 'María López'): Venta
{
    return cobrador()->cobrar(
        sesion: $turno,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante($precio))],
        pagos: $pagos,
        idempotencyKey: Str::uuid()->toString(),
        nombreCliente: $nombre,
        dniCliente: $dni,
    );
}

function maria(): Cliente
{
    return Cliente::query()->where('dni', DNI_MARIA)->firstOrFail();
}

function abonar(string $monto, FormaAbono $forma = FormaAbono::Efectivo, ?string $clave = null, ?User $quien = null): AbonoCredito
{
    return app(CreditoService::class)->abonar(
        cliente: maria(),
        tienda: laTienda(),
        usuario: $quien ?? elCajero(),
        forma: $forma,
        monto: $monto,
        referencia: null,
        idempotencyKey: $clave ?? Str::uuid()->toString(),
    );
}

it('fiar toda la venta crea al cliente por su identidad, sube el saldo y no entra al efectivo', function (): void {
    $turno = turnoAbierto();

    $venta = fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    expect(maria()->saldo_credito)->toBe('55.00')
        ->and(maria()->nombre)->toBe('María López')
        ->and($venta->cliente_id)->toBe(maria()->id)
        ->and($venta->cliente_dni)->toBe(DNI_MARIA);

    $movimiento = MovimientoCredito::query()->sole();
    expect($movimiento->tipo)->toBe(TipoMovimientoCredito::Cargo)
        ->and($movimiento->saldo_resultante)->toBe('55.00');

    $resumen = app(CerrarCajaService::class)->resumen($turno);
    expect($resumen['efectivo'])->toBe('0.00')
        ->and($resumen['credito'])->toBe('55.00')
        ->and($resumen['esperado'])->toBe('500.00');
});

it('parte en efectivo y el resto fiado', function (): void {
    $turno = turnoAbierto();

    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '35.00'), new PagoDeVenta(FormaPago::Efectivo, '20.00')]);

    expect(maria()->saldo_credito)->toBe('35.00');
    expect(app(CerrarCajaService::class)->resumen($turno)['esperado'])->toBe('520.00');
});

it('sin nombre no se fía, y no queda venta ni número quemado', function (): void {
    $turno = turnoAbierto();

    expect(fn () => fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')], nombre: '  '))
        ->toThrow(CreditoException::class, 'el nombre completo');

    expect(fn () => fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')], dni: null, nombre: null))
        ->toThrow(CreditoException::class);

    expect(Venta::query()->count())->toBe(0)
        ->and(Cliente::query()->count())->toBe(0);
});

it('con la identidad mal escrita no se fía: si se escribe, van los 13 dígitos', function (): void {
    $turno = turnoAbierto();

    expect(fn () => fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')], dni: '0801199'))
        ->toThrow(CreditoException::class, '13 dígitos');

    expect(Cliente::query()->count())->toBe(0);
});

it('16-dic-2026: con solo el nombre se fía, y la segunda vez se le reconoce por el nombre', function (): void {
    $turno = turnoAbierto();

    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')], dni: null, nombre: 'Juan Pérez');
    fiar($turno, '45.00', [new PagoDeVenta(FormaPago::Credito, '45.00')], dni: null, nombre: 'JUAN PÉREZ ');

    $juan = Cliente::query()->sole();

    expect($juan->dni)->toBeNull()
        ->and($juan->nombre)->toBe('Juan Pérez')
        ->and($juan->saldo_credito)->toBe('100.00')
        ->and(Venta::query()->pluck('cliente_id')->unique()->all())->toBe([$juan->id]);
});

it('lo fiado no puede pasarse de lo que falta por pagar', function (): void {
    $turno = turnoAbierto();

    expect(fn () => fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Tarjeta, '30.00'), new PagoDeVenta(FormaPago::Credito, '30.00')]))
        ->toThrow(CreditoException::class, 'solo quedan L 25.00');
});

it('la segunda vez se le reconoce por la identidad: un solo cliente, el saldo se acumula', function (): void {
    $turno = turnoAbierto();

    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);
    fiar($turno, '45.00', [new PagoDeVenta(FormaPago::Credito, '45.00')], nombre: 'Otro nombre cualquiera');

    expect(Cliente::query()->count())->toBe(1)
        ->and(maria()->nombre)->toBe('María López')
        ->and(maria()->saldo_credito)->toBe('100.00');
});

it('con RTN también se fía', function (): void {
    $turno = turnoAbierto();
    $empresa = Cliente::create(['nombre' => 'Comercial El Sol', 'rtn' => '08011998501234', 'activo' => true]);

    cobrador()->cobrar(
        sesion: $turno,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('55.00'))],
        pagos: [new PagoDeVenta(FormaPago::Credito, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
        cliente: $empresa,
    );

    expect($empresa->refresh()->saldo_credito)->toBe('55.00');
});

it('anular la venta fiada baja el saldo', function (): void {
    $turno = turnoAbierto();
    $venta = fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    cobrador()->anular($venta, elCajero(), 'Se equivocó de producto');

    expect(maria()->saldo_credito)->toBe('0.00')
        ->and(MovimientoCredito::query()->where('tipo', TipoMovimientoCredito::AnulacionVenta->value)->sole()->monto)->toBe('-55.00');
});

it('la devolución de lo fiado baja el saldo y solo el resto sale en efectivo', function (): void {
    $turno = turnoAbierto();
    $venta = fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '35.00'), new PagoDeVenta(FormaPago::Efectivo, '20.00')]);

    $devolucion = app(DevolverVentaService::class)->devolver(
        $venta,
        elCajero(),
        [$venta->lineas()->sole()->id => ['cantidad' => '1']],
        'No le gustó',
        Str::uuid()->toString(),
    );

    expect($devolucion->a_credito)->toBe('35.00')
        ->and($devolucion->enEfectivo())->toBe('20.00')
        ->and(maria()->saldo_credito)->toBe('0.00');

    // Entró 20 en efectivo y salieron 20: el cajón queda con el fondo.
    $resumen = app(CerrarCajaService::class)->resumen($turno);
    expect($resumen['devuelto'])->toBe('20.00')
        ->and($resumen['esperado'])->toBe('500.00');
});

it('el abono en efectivo entra al arqueo del turno y el cierre cuadra', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    $abono = abonar('30.00');

    expect($abono->numero)->toStartWith('A-')
        ->and($abono->saldo_anterior)->toBe('55.00')
        ->and($abono->saldo_despues)->toBe('25.00')
        ->and($abono->caja_sesion_id)->toBe($turno->id)
        ->and(maria()->saldo_credito)->toBe('25.00');

    $cerrada = app(CerrarCajaService::class)->cerrar($turno, elCajero(), '530.00');

    expect($cerrada->total_abonos_efectivo)->toBe('30.00')
        ->and($cerrada->total_credito)->toBe('55.00')
        ->and($cerrada->efectivoEsperado())->toBe('530.00')
        ->and($cerrada->diferencia)->toBe('0.00');
});

it('el abono por transferencia o depósito solo se registra: no entra al arqueo', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    abonar('30.00', FormaAbono::Transferencia);
    abonar('5.00', FormaAbono::Deposito);

    $resumen = app(CerrarCajaService::class)->resumen($turno);
    expect($resumen['abonos_efectivo'])->toBe('0.00')
        ->and($resumen['abonos_otros'])->toBe('35.00')
        ->and($resumen['esperado'])->toBe('500.00')
        ->and(maria()->saldo_credito)->toBe('20.00');
});

it('no se abona más de lo que debe, ni a quien no debe', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    expect(fn () => abonar('60.00'))->toThrow(CreditoException::class, 'es más de lo que debe');
    expect(fn () => abonar('0'))->toThrow(CreditoException::class);

    abonar('55.00');
    expect(fn () => abonar('1.00'))->toThrow(CreditoException::class, 'no debe nada');
});

it('sin turno abierto no se recibe efectivo, pero una transferencia sí', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    $otra = User::factory()->create();

    expect(fn () => abonar('10.00', quien: $otra))->toThrow(CreditoException::class, 'abrí tu turno');

    $abono = abonar('10.00', FormaAbono::Transferencia, quien: $otra);
    expect($abono->caja_sesion_id)->toBeNull()
        ->and(maria()->saldo_credito)->toBe('45.00');
});

it('el doble clic no registra dos abonos', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    $primero = abonar('10.00', clave: 'clave-repetida');
    $segundo = abonar('10.00', clave: 'clave-repetida');

    expect($segundo->id)->toBe($primero->id)
        ->and(AbonoCredito::query()->count())->toBe(1)
        ->and(maria()->saldo_credito)->toBe('45.00');
});

it('anular un abono vuelve a subir el saldo; el de efectivo, solo con su turno abierto', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    $abono = abonar('10.00');
    app(CreditoService::class)->anularAbono($abono, elCajero(), 'Se registró dos veces');

    expect(maria()->saldo_credito)->toBe('55.00')
        ->and(app(CerrarCajaService::class)->resumen($turno)['abonos_efectivo'])->toBe('0.00');

    $otro = abonar('10.00');
    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '510.00');

    expect(fn () => app(CreditoService::class)->anularAbono($otro, elCajero(), 'Tarde'))
        ->toThrow(CreditoException::class, 'su turno ya se cerró');
});

it('el saldo guardado es exactamente la suma de los movimientos (§8.3 #5)', function (): void {
    $turno = turnoAbierto();
    $venta = fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);
    fiar($turno, '45.50', [new PagoDeVenta(FormaPago::Credito, '40.25'), new PagoDeVenta(FormaPago::Efectivo, '5.25')]);
    abonar('12.30');
    abonar('7.70', FormaAbono::Transferencia);
    cobrador()->anular($venta, elCajero(), 'Prueba');

    expect(app(CreditoService::class)->saldoSegunMovimientos(maria()))->toBe(maria()->saldo_credito)
        ->and(maria()->saldo_credito)->toBe('20.25');
});

it('la cuenta es append-only: un movimiento no se edita ni se borra', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    expect(fn () => DB::table('movimientos_credito')->update(['monto' => '1.00']))->toThrow(QueryException::class);
    expect(fn () => DB::table('movimientos_credito')->delete())->toThrow(QueryException::class);
});

it('el ticket fiado dice cómo quedó la cuenta y pide la firma', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '45.00', [new PagoDeVenta(FormaPago::Credito, '45.00')]);
    $venta = fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('Crédito')
        ->assertSee('Saldo de su cuenta')
        ->assertSee('100.00')
        ->assertSee('Firma de quien recibe al crédito');
});

it('el recibo de abono sale con el saldo de antes y el de después', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);
    $abono = abonar('30.00');

    $this->get(route('credito.abono', $abono))
        ->assertOk()
        ->assertSee('RECIBO DE ABONO')
        ->assertSee($abono->numero)
        ->assertSee('María López')
        ->assertSee('0801-1990-12345')
        ->assertSee('55.00')
        ->assertSee('25.00');
});

it('en la caja: Crédito pide identidad, reconoce al que ya debe y cobra', function (): void {
    turnoAbierto();
    fiar(CajaSesion::query()->firstOrFail(), '45.00', [new PagoDeVenta(FormaPago::Credito, '45.00')]);
    $variante = unaVariante('55.00');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'credito')
        ->assertSet('credito', '55.00')
        ->assertSet('tipoCliente', 'dni')
        ->call('elegirTipoCliente', 'final')
        ->assertSet('tipoCliente', 'dni')
        ->set('clienteDni', '0801-1990-12345')
        ->call('buscarPorDni', '0801-1990-12345')
        ->assertSet('clienteNombre', 'María López')
        ->assertSee('Ya debe')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    expect(maria()->saldo_credito)->toBe('100.00');
});

it('en la caja: mixto con efectivo y crédito', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'mixto')
        ->call('alternarMixta', 'efectivo')
        ->call('alternarMixta', 'credito')
        ->set('efectivo', '20.00')
        ->call('completarCon', 'credito')
        ->assertSet('credito', '35.00')
        ->set('clienteDni', '0801-1990-12345')
        ->set('clienteNombre', 'María López')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    expect(maria()->saldo_credito)->toBe('35.00');
});

it('en la caja: crédito con solo el nombre, y al volver se le reconoce y se ve cuánto debe', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'credito')
        ->assertSet('tipoCliente', 'dni')
        ->assertSee('Identidad (DNI) · opcional')
        ->set('clienteNombre', 'Juan Pérez')
        ->call('cobrar')
        ->assertSet('errorCliente', '')
        ->assertCount('lineas', 0);

    $juan = Cliente::query()->sole();

    expect($juan->dni)->toBeNull()
        ->and($juan->saldo_credito)->toBe('55.00');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'credito')
        ->set('clienteNombre', 'JUAN PÉREZ')
        ->call('buscarPorNombre', 'JUAN PÉREZ')
        ->assertSet('clienteId', $juan->id)
        ->assertSee('Ya debe')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    expect($juan->refresh()->saldo_credito)->toBe('110.00')
        ->and(Cliente::query()->count())->toBe(1);
});

it('en la caja: sin nombre no se fía, aunque la identidad sea opcional', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'credito')
        ->call('cobrar')
        ->assertSet('errorCliente', 'Falta el nombre completo de quien se lleva el fiado.')
        ->assertCount('lineas', 1);

    expect(Venta::query()->count())->toBe(0);
});

it('Créditos lista a quien debe y abona desde ahí', function (): void {
    $turno = turnoAbierto();
    fiar($turno, '55.00', [new PagoDeVenta(FormaPago::Credito, '55.00')]);

    Livewire::test(ListCreditos::class)
        ->assertCanSeeTableRecords([maria()])
        ->callTableAction('abonar', maria(), data: ['forma' => 'efectivo', 'monto' => '15.00'])
        ->assertHasNoTableActionErrors();

    expect(maria()->saldo_credito)->toBe('40.00');

    Livewire::test(ViewCredito::class, ['record' => maria()->getRouteKey()])
        ->assertOk()
        ->assertSee('María López');
});
