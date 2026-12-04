<?php

declare(strict_types=1);

use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| CORRECCIÓN DE LOS DATOS VIEJOS DEL VUELTO (14-oct-2026)
|--------------------------------------------------------------------------
| La migración 2026_10_14_120000 corrige lo que ya se guardó con el error:
| pagos con el vuelto adentro y turnos cerrados con un faltante falso.
| Estos tests arman datos con la FORMA VIEJA y le corren la corrección.
*/

/**
 * Cobra y deja el pago como lo guardaba el sistema antes: lo entregado en
 * `monto`, sin `recibido`.
 *
 * @param array<int, PagoDeVenta> $pagos
 */
function ventaConLaFormaVieja(CajaSesion $sesion, string $precio, array $pagos): Venta
{
    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante($precio))],
        pagos: $pagos,
        idempotencyKey: Str::uuid()->toString(),
    );

    DB::table('pagos_venta')->where('venta_id', $venta->id)->delete();

    foreach ($pagos as $pago) {
        DB::table('pagos_venta')->insert([
            'venta_id'   => $venta->id,
            'forma_pago' => $pago->formaPago->value,
            'monto'      => $pago->monto,
            'recibido'   => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $venta;
}

function correrLaCorreccion(): void
{
    $migracion = require database_path('migrations/2026_10_14_120000_separar_vuelto_de_pagos_venta.php');
    $migracion->corregirDatos();
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);
});

it('deja en el pago lo que quedó y guarda lo entregado', function (): void {
    $venta = ventaConLaFormaVieja(turnoAbierto(), '54.00', [new PagoDeVenta(FormaPago::Efectivo, '60.00')]);

    correrLaCorreccion();

    $pago = $venta->pagos()->sole();

    expect((string) $pago->monto)->toBe('54.00')
        ->and((string) $pago->recibido)->toBe('60.00');
});

it('en un pago mixto le quita el vuelto al efectivo, no a la tarjeta', function (): void {
    $venta = ventaConLaFormaVieja(turnoAbierto(), '100.00', [
        new PagoDeVenta(FormaPago::Tarjeta, '70.00'),
        new PagoDeVenta(FormaPago::Efectivo, '50.00'),
    ]);

    correrLaCorreccion();

    $pagos = $venta->pagos()->orderBy('id')->get();

    expect((string) $pagos[0]->monto)->toBe('70.00')
        ->and($pagos[0]->recibido)->toBeNull()
        ->and((string) $pagos[1]->monto)->toBe('30.00')
        ->and((string) $pagos[1]->recibido)->toBe('50.00');
});

it('no toca una venta pagada exacta, solo le anota lo recibido', function (): void {
    $venta = ventaConLaFormaVieja(turnoAbierto(), '55.00', [new PagoDeVenta(FormaPago::Efectivo, '55.00')]);

    correrLaCorreccion();

    $pago = $venta->pagos()->sole();

    expect((string) $pago->monto)->toBe('55.00')
        ->and((string) $pago->recibido)->toBe('55.00');
});

it('recalcula el turno cerrado sin tocar lo contado, y lo deja en la bitácora', function (): void {
    $sesion = turnoAbierto();   // fondo 500.00
    ventaConLaFormaVieja($sesion, '54.00', [new PagoDeVenta(FormaPago::Efectivo, '60.00')]);

    // Cerrado con el error: esperaba 560, se contaron 554 → «faltante» de 6.
    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, elCajero(), '554.00');
    expect((string) $cerrada->diferencia)->toBe('-6.00');

    correrLaCorreccion();

    $cerrada->refresh();

    expect((string) $cerrada->total_efectivo)->toBe('54.00')
        ->and((string) $cerrada->diferencia)->toBe('0.00')
        // Lo que se contó esa noche es el respaldo del arqueo: no se toca.
        ->and((string) $cerrada->monto_contado)->toBe('554.00');

    $bitacora = DB::table('activity_log')
        ->where('subject_type', CajaSesion::class)
        ->where('subject_id', $cerrada->id)
        ->sole();

    expect($bitacora->description)->toContain('vuelto')
        ->and(json_decode((string) $bitacora->attribute_changes, true))->toBe([
            'attributes' => ['total_efectivo' => '54.00', 'diferencia' => '0.00'],
            'old'        => ['total_efectivo' => '60.00', 'diferencia' => '-6.00'],
        ]);
});

it('no recalcula ni anota un turno que ya cuadraba', function (): void {
    $sesion = turnoAbierto();
    ventaConLaFormaVieja($sesion, '55.00', [new PagoDeVenta(FormaPago::Efectivo, '55.00')]);
    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, elCajero(), '555.00');

    correrLaCorreccion();

    expect((string) $cerrada->refresh()->diferencia)->toBe('0.00')
        ->and(DB::table('activity_log')->where('subject_type', CajaSesion::class)->count())->toBe(0);
});

it('correrla dos veces no cambia nada la segunda', function (): void {
    $venta = ventaConLaFormaVieja(turnoAbierto(), '54.00', [new PagoDeVenta(FormaPago::Efectivo, '60.00')]);

    correrLaCorreccion();
    correrLaCorreccion();

    $pago = $venta->pagos()->sole();

    expect((string) $pago->monto)->toBe('54.00')
        ->and((string) $pago->recibido)->toBe('60.00');
});

it('la base rechaza un «recibido» en tarjeta o menor que lo que quedó (§9.C4)', function (): void {
    $venta = ventaConLaFormaVieja(turnoAbierto(), '54.00', [new PagoDeVenta(FormaPago::Efectivo, '54.00')]);

    $insertar = fn (string $forma, string $monto, string $recibido) => DB::table('pagos_venta')->insert([
        'venta_id'   => $venta->id,
        'forma_pago' => $forma,
        'monto'      => $monto,
        'recibido'   => $recibido,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // A la tarjeta no se le da vuelto: no tiene «recibido».
    // Cada intento en su savepoint: en Postgres, después de un error la
    // transacción del test queda abortada y el segundo fallaría por eso.
    expect(fn () => DB::transaction(fn () => $insertar('tarjeta', '10.00', '10.00')))
        ->toThrow(QueryException::class, 'pagos_venta_recibido_valido');

    // Nadie entrega MENOS de lo que se queda en la caja.
    expect(fn () => DB::transaction(fn () => $insertar('efectivo', '10.00', '9.99')))
        ->toThrow(QueryException::class, 'pagos_venta_recibido_valido');
});
