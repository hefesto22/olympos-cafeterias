<?php

declare(strict_types=1);

use App\Domain\Exceptions\CreditoException;
use App\Domain\Exceptions\VentaException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\TipoMovimientoCredito;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Models\CajaSesion;
use App\Models\Cliente;
use App\Models\CorreccionPago;
use App\Models\MovimientoCredito;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use App\Services\Credito\CreditoService;
use App\Services\Venta\CorregirPagoService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| CAMBIAR CÓMO SE COBRÓ UNA VENTA (15-dic-2026)
|--------------------------------------------------------------------------
| "Puso efectivo pero era a crédito, entonces que la edite desde ahí." La
| cajera, con su turno abierto; con motivo; el arqueo y la cuenta del
| cliente quedan como si se hubiera cobrado bien desde el principio.
*/

const CP_DNI = '0801199054321';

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
function cpVender(CajaSesion $turno, string $precio, array $pagos, ?string $dni = null, ?string $nombre = null): Venta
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

function cpCliente(): Cliente
{
    return Cliente::query()->firstOrCreate(['dni' => CP_DNI], ['nombre' => 'DOÑA MARÍA', 'activo' => true]);
}

/**
 * @param array<int, PagoDeVenta> $pagos
 */
function cpCorregir(Venta $venta, array $pagos, ?Cliente $cliente = null, ?User $quien = null): Venta
{
    return app(CorregirPagoService::class)->corregir($venta, $pagos, $cliente, $quien ?? elCajero(), 'La marqué en efectivo y era fiado');
}

it('de efectivo a crédito: sale del arqueo, sube la cuenta del cliente y queda registrado', function (): void {
    $turno = turnoAbierto();
    // Pagó con 300 y se le dieron 14 de vuelto: en la caja quedaron 286.
    $venta = cpVender($turno, '286.00', [new PagoDeVenta(FormaPago::Efectivo, '300.00')]);

    expect(app(CerrarCajaService::class)->resumen($turno->refresh())['efectivo'])->toBe('286.00');

    $corregida = cpCorregir($venta, [new PagoDeVenta(FormaPago::Credito, '286.00')], cpCliente());

    $resumen = app(CerrarCajaService::class)->resumen($turno->refresh());
    $correccion = CorreccionPago::query()->sole();

    expect($resumen['efectivo'])->toBe('0.00')
        ->and($resumen['credito'])->toBe('286.00')
        ->and($corregida->pagos()->sole()->forma_pago)->toBe(FormaPago::Credito)
        ->and($corregida->cliente_id)->toBe(cpCliente()->id)
        ->and($corregida->cliente_nombre)->toBe('DOÑA MARÍA')
        ->and($corregida->numero)->toBe($venta->numero)
        ->and($corregida->total)->toBe($venta->total)
        ->and(cpCliente()->saldo_credito)->toBe('286.00')
        ->and(app(CreditoService::class)->saldoSegunMovimientos(cpCliente()))->toBe('286.00')
        ->and(MovimientoCredito::query()->sole()->tipo)->toBe(TipoMovimientoCredito::CorreccionPago)
        // JSONB no guarda el orden de las claves: se compara sin orden.
        ->and($correccion->antes)->toEqual([['forma_pago' => 'efectivo', 'monto' => '286.00', 'referencia' => null, 'recibido' => '300.00']])
        ->and($correccion->despues)->toEqual([['forma_pago' => 'credito', 'monto' => '286.00', 'referencia' => null]])
        ->and($correccion->motivo)->toBe('La marqué en efectivo y era fiado');
});

it('de crédito a efectivo: la cuenta del cliente baja a lo que debía antes', function (): void {
    $turno = turnoAbierto();
    $venta = cpVender($turno, '150.00', [new PagoDeVenta(FormaPago::Credito, '150.00')], CP_DNI, 'Doña María');

    expect(cpCliente()->saldo_credito)->toBe('150.00');

    cpCorregir($venta, [new PagoDeVenta(FormaPago::Efectivo, '150.00')]);

    expect(cpCliente()->saldo_credito)->toBe('0.00')
        ->and(app(CreditoService::class)->saldoSegunMovimientos(cpCliente()))->toBe('0.00')
        ->and(app(CerrarCajaService::class)->resumen($turno->refresh())['efectivo'])->toBe('150.00');
});

it('pago mixto: parte efectivo y parte fiado', function (): void {
    $turno = turnoAbierto();
    $venta = cpVender($turno, '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);

    cpCorregir($venta, [new PagoDeVenta(FormaPago::Efectivo, '100.00'), new PagoDeVenta(FormaPago::Credito, '186.00')], cpCliente());

    $resumen = app(CerrarCajaService::class)->resumen($turno->refresh());

    expect($resumen['efectivo'])->toBe('100.00')
        ->and($resumen['credito'])->toBe('186.00')
        ->and(cpCliente()->saldo_credito)->toBe('186.00');
});

it('los pagos tienen que sumar exacto el total', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);

    expect(fn () => cpCorregir($venta, [new PagoDeVenta(FormaPago::Tarjeta, '280.00')]))
        ->toThrow(VentaException::class, 'tienen que dar lo mismo');

    expect($venta->pagos()->sole()->forma_pago)->toBe(FormaPago::Efectivo);
});

it('para pasarla a crédito hace falta un cliente con nombre; la identidad es opcional (16-dic-2026)', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);
    $soloNombre = Cliente::create(['nombre' => 'JUAN', 'activo' => true]);

    expect(fn () => cpCorregir($venta, [new PagoDeVenta(FormaPago::Credito, '286.00')]))->toThrow(CreditoException::class);

    cpCorregir($venta, [new PagoDeVenta(FormaPago::Credito, '286.00')], $soloNombre);

    expect($soloNombre->refresh()->saldo_credito)->toBe('286.00')
        ->and($venta->refresh()->cliente_nombre)->toBe('JUAN')
        ->and($venta->cliente_dni)->toBeNull();
});

it('con el turno cerrado ya no se cambia: el arqueo ya se contó', function (): void {
    $turno = turnoAbierto();
    $venta = cpVender($turno, '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);

    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '786.00');

    expect(fn () => cpCorregir($venta, [new PagoDeVenta(FormaPago::Tarjeta, '286.00')]))
        ->toThrow(VentaException::class, 'el turno ya se cerró');
});

it('otra persona sin permiso de anular no cambia los pagos de un turno ajeno', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);

    expect(fn () => cpCorregir($venta, [new PagoDeVenta(FormaPago::Tarjeta, '286.00')], quien: User::factory()->create()))
        ->toThrow(VentaException::class, 'es de otro turno');
});

it('sin cambios no deja corrección', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '300.00')]);

    expect(fn () => cpCorregir($venta, [new PagoDeVenta(FormaPago::Efectivo, '286.00')]))->toThrow(VentaException::class, 'Ya estaba cobrada así');
    expect(CorreccionPago::query()->count())->toBe(0);
});

it('anular después de corregir revierte lo fiado nuevo, no lo viejo', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);

    cpCorregir($venta, [new PagoDeVenta(FormaPago::Credito, '286.00')], cpCliente());
    cobrador()->anular($venta->refresh(), elCajero(), 'La clienta no se lo llevó');

    expect(cpCliente()->saldo_credito)->toBe('0.00');
});

it('la corrección es append-only', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);
    cpCorregir($venta, [new PagoDeVenta(FormaPago::Tarjeta, '286.00')]);

    expect(fn () => DB::table('correcciones_pago')->update(['motivo' => 'otro']))->toThrow(QueryException::class)
        ->and(fn () => DB::table('correcciones_pago')->delete())->toThrow(QueryException::class);
});

it('desde Ventas del día: «Cambiar pago» a crédito con el cliente elegido', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);

    Livewire::test(ListVentas::class)
        ->assertTableActionVisible('corregirPago', $venta)
        ->callTableAction('corregirPago', $venta, data: [
            'forma'      => 'credito',
            'cliente_id' => cpCliente()->id,
            'motivo'     => 'Era fiado, me equivoqué',
        ])
        ->assertHasNoTableActionErrors();

    expect($venta->refresh()->pagos()->sole()->forma_pago)->toBe(FormaPago::Credito)
        ->and(cpCliente()->saldo_credito)->toBe('286.00');
});

it('desde Ventas del día: a crédito sin cliente no se guarda', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);

    Livewire::test(ListVentas::class)
        ->callTableAction('corregirPago', $venta, data: ['forma' => 'credito', 'motivo' => 'Era fiado, me equivoqué'])
        ->assertHasTableActionErrors(['cliente_id']);

    expect($venta->refresh()->pagos()->sole()->forma_pago)->toBe(FormaPago::Efectivo);
});

it('con el turno cerrado el botón no aparece', function (): void {
    $turno = turnoAbierto();
    $venta = cpVender($turno, '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);
    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '786.00');

    Livewire::test(ListVentas::class)
        ->assertTableActionHidden('corregirPago', $venta);
});

it('el detalle de la venta dice qué se cambió, quién y por qué', function (): void {
    $venta = cpVender(turnoAbierto(), '286.00', [new PagoDeVenta(FormaPago::Efectivo, '286.00')]);
    cpCorregir($venta, [new PagoDeVenta(FormaPago::Credito, '286.00')], cpCliente());

    Livewire::test(ViewVenta::class, ['record' => $venta->id])
        ->assertSee('Pago cambiado')
        ->assertSee('Efectivo L 286.00 → Crédito L 286.00')
        ->assertSee('La marqué en efectivo y era fiado');
});
