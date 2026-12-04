<?php

declare(strict_types=1);

use App\Domain\Exceptions\VentaException;
use App\Domain\Venta\PagoDeVenta;
use App\Domain\Venta\PagosNetos;
use App\Enums\FormaPago;
use App\Support\Dinero;

/*
|--------------------------------------------------------------------------
| LO QUE QUEDA EN LA CAJA (14-oct-2026)
|--------------------------------------------------------------------------
| El pago guarda lo que se quedó, no lo que se entregó. Con el vuelto
| adentro, el arqueo esperaba plata que salió por el mostrador: cada vuelto
| era un faltante que nadie robó. Al céntimo, con los números del golden
| test §9.C9.1.
*/

/**
 * @param list<array{forma_pago: FormaPago, monto: string, recibido: string|null, referencia: string|null}> $netos
 */
function sumaDeMontos(array $netos): string
{
    return Dinero::redondear(Dinero::sumar('0', ...array_column($netos, 'monto')));
}

it('con vuelto guarda lo que queda y aparte lo entregado', function (): void {
    $netos = PagosNetos::de('54.00', [new PagoDeVenta(FormaPago::Efectivo, '60.00')]);

    expect($netos)->toHaveCount(1)
        ->and($netos[0]['monto'])->toBe('54.00')
        ->and($netos[0]['recibido'])->toBe('60.00');
});

it('golden §9.C9.1: paga L 3,000.00 por L 2,999.50 → queda 2,999.50 y vuelto 0.50', function (): void {
    $netos = PagosNetos::de('2999.50', [new PagoDeVenta(FormaPago::Efectivo, '3000.00')]);

    expect($netos[0]['monto'])->toBe('2999.50')
        ->and($netos[0]['recibido'])->toBe('3000.00')
        ->and(sumaDeMontos($netos))->toBe('2999.50');
});

it('golden §9.C9.1 mixto exacto: L 2,000 tarjeta + L 999.50 efectivo no tiene vuelto', function (): void {
    $netos = PagosNetos::de('2999.50', [
        new PagoDeVenta(FormaPago::Tarjeta, '2000.00', referencia: '4242'),
        new PagoDeVenta(FormaPago::Efectivo, '999.50'),
    ]);

    expect($netos[0])->toMatchArray(['forma_pago' => FormaPago::Tarjeta, 'monto' => '2000.00', 'recibido' => null, 'referencia' => '4242'])
        ->and($netos[1])->toMatchArray(['forma_pago' => FormaPago::Efectivo, 'monto' => '999.50', 'recibido' => '999.50']);
});

it('mixto con vuelto: el vuelto sale del efectivo, nunca de la tarjeta', function (): void {
    $netos = PagosNetos::de('2999.50', [
        new PagoDeVenta(FormaPago::Tarjeta, '2000.00'),
        new PagoDeVenta(FormaPago::Efectivo, '1000.00'),
    ]);

    expect($netos[0]['monto'])->toBe('2000.00')
        ->and($netos[1]['monto'])->toBe('999.50')
        ->and($netos[1]['recibido'])->toBe('1000.00')
        ->and(sumaDeMontos($netos))->toBe('2999.50');
});

it('la suma de lo que queda es SIEMPRE el total', function (string $total, array $pagos): void {
    expect(sumaDeMontos(PagosNetos::de($total, $pagos)))->toBe($total);
})->with([
    'exacto'         => ['55.00', [new PagoDeVenta(FormaPago::Efectivo, '55.00')]],
    'billete grande' => ['17.25', [new PagoDeVenta(FormaPago::Efectivo, '500.00')]],
    'dos efectivos'  => ['100.00', [new PagoDeVenta(FormaPago::Efectivo, '50.00'), new PagoDeVenta(FormaPago::Efectivo, '80.00')]],
    'transferencia'  => ['300.00', [new PagoDeVenta(FormaPago::Transferencia, '200.00'), new PagoDeVenta(FormaPago::Efectivo, '200.00')]],
]);

it('con dos efectivos, el vuelto sale del último', function (): void {
    $netos = PagosNetos::de('100.00', [
        new PagoDeVenta(FormaPago::Efectivo, '50.00'),
        new PagoDeVenta(FormaPago::Efectivo, '80.00'),
    ]);

    expect($netos[0]['monto'])->toBe('50.00')
        ->and($netos[1]['monto'])->toBe('50.00')
        ->and($netos[1]['recibido'])->toBe('80.00');
});

it('un efectivo que se devolvió entero no deja pago', function (): void {
    $netos = PagosNetos::de('100.00', [
        new PagoDeVenta(FormaPago::Tarjeta, '100.00'),
        new PagoDeVenta(FormaPago::Efectivo, '50.00'),
    ]);

    expect($netos)->toHaveCount(1)
        ->and($netos[0]['forma_pago'])->toBe(FormaPago::Tarjeta);
});

it('no da vuelto de una tarjeta', function (): void {
    PagosNetos::de('100.00', [new PagoDeVenta(FormaPago::Tarjeta, '120.00')]);
})->throws(VentaException::class);

it('no acepta un pago que no alcanza', function (): void {
    PagosNetos::de('100.00', [new PagoDeVenta(FormaPago::Efectivo, '99.99')]);
})->throws(VentaException::class);
