<?php

declare(strict_types=1);

use App\Domain\Exceptions\VentaException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| COBRAR UNA VENTA
|--------------------------------------------------------------------------
| Acá se junta todo: el correlativo con lock, los snapshots congelados, la
| idempotencia contra el doble clic y la validación del vuelto. Es el punto
| donde el sistema toca dinero de verdad.
|
| Los escenarios (laTienda, elCajero, turnoAbierto, unaVariante, lineaDe,
| cobrador) viven en tests/Pest.php. Pest NO comparte funciones entre
| archivos de test, así que declararlas acá dejaba a los demás archivos sin
| ellas.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);
});

it('cobra una venta y le asigna su correlativo', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('115.00');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '115.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    expect($venta->numero)->toBe('PRINCIPAL-000001')
        ->and($venta->estado)->toBe(EstadoVenta::Cobrada)
        ->and((string) $venta->total)->toBe('115.00')
        ->and((string) $venta->base_imponible)->toBe('100.00')
        ->and((string) $venta->isv)->toBe('15.00')
        ->and($venta->lineas)->toHaveCount(1)
        ->and($venta->pagos)->toHaveCount(1);
});

it('el doble clic de la cajera NO crea dos ventas (§8.3 #4)', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante();
    $clave = Str::uuid()->toString();

    $args = [
        'sesion'         => $sesion,
        'cajero'         => elCajero(),
        'lineas'         => [lineaDe($variante)],
        'pagos'          => [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        'idempotencyKey' => $clave,
    ];

    $primera = cobrador()->cobrar(...$args);
    $segunda = cobrador()->cobrar(...$args);

    expect($segunda->id)->toBe($primera->id)
        ->and(Venta::query()->count())->toBe(1)
        // Y lo más importante: el reintento NO quemó un segundo correlativo.
        ->and($segunda->numero)->toBe('PRINCIPAL-000001');
});

it('congela los snapshots aunque el catálogo cambie después', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('55.00', '15.0000');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    // Sube el precio y el costo DESPUÉS de la venta.
    $variante->update(['precio_venta' => '99.00', 'costo' => '40.0000']);

    $linea = $venta->lineas()->firstOrFail();

    // El histórico no se mueve: es de lo que depende el reporte de márgenes.
    expect((string) $linea->precio_unitario)->toBe('55.00')
        ->and((string) $linea->costo_unitario)->toBe('15.0000')
        ->and($linea->descripcion)->toBe('Latte 12 oz');
});

it('guarda los modificadores con su nombre y cargo congelados', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('55.00');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante, modificadores: [
            ['nombre' => 'Leche de almendra', 'precio_extra' => '20.00'],
            ['nombre' => 'Sin azúcar', 'precio_extra' => '0.00'],
        ])],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '75.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $linea = $venta->lineas()->firstOrFail();

    expect((string) $venta->total)->toBe('75.00')
        ->and($linea->modificadores)->toHaveCount(2)
        ->and($linea->modificadores->pluck('nombre')->all())
        ->toBe(['Leche de almendra', 'Sin azúcar']);
});

it('acepta pago mixto: parte tarjeta, parte efectivo', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('200.00');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [
            new PagoDeVenta(FormaPago::Tarjeta, '150.00', referencia: '4242'),
            new PagoDeVenta(FormaPago::Efectivo, '50.00'),
        ],
        idempotencyKey: Str::uuid()->toString(),
    );

    expect($venta->pagos)->toHaveCount(2)
        ->and((string) $venta->total)->toBe('200.00');
});

it('rechaza un pago que no alcanza', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('100.00');

    expect(fn () => cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '90.00')],
        idempotencyKey: Str::uuid()->toString(),
    ))->toThrow(VentaException::class);
});

it('no da vuelto sobre un pago con tarjeta', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('100.00');

    // Pagó 120 con tarjeta: devolver 20 en efectivo sería sacar plata de la
    // caja sin respaldo.
    expect(fn () => cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Tarjeta, '120.00')],
        idempotencyKey: Str::uuid()->toString(),
    ))->toThrow(VentaException::class);
});

it('permite vuelto cuando el exceso está cubierto por efectivo', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('100.00');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '200.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    expect((string) $venta->total)->toBe('100.00');
});

it('el pago guarda lo que QUEDA en la caja; lo entregado y el vuelto van aparte', function (): void {
    $venta = cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('54.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '60.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $pago = $venta->pagos()->sole();

    // Antes se guardaba 60.00 y el arqueo esperaba esos 6 que salieron.
    expect((string) $pago->monto)->toBe('54.00')
        ->and((string) $pago->recibido)->toBe('60.00')
        ->and($venta->vuelto())->toBe('6.00')
        ->and((string) $venta->pagos()->sum('monto'))->toBe((string) $venta->total);
});

it('lo cobrado después de medianoche lleva el día nuevo, y el arqueo del turno lo incluye', function (): void {
    $noche = Carbon::today()->setTime(23, 0);
    $this->travelTo($noche);

    $sesion = turnoAbierto();                     // fondo 500.00, abierto a las 23:00
    $antes = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('50.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $this->travelTo($noche->copy()->addMinutes(90));   // 00:30 del día siguiente
    $despues = cobrador()->cobrar(
        sesion: $sesion->refresh(),
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('30.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '30.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    expect($antes->fecha_operacion->toDateString())->toBe($noche->toDateString())
        ->and($despues->fecha_operacion->toDateString())->toBe($noche->copy()->addDay()->toDateString());

    // El arqueo es por TURNO: las dos ventas cuentan, una de cada día.
    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, elCajero(), '580.00');

    expect((string) $cerrada->total_efectivo)->toBe('80.00')
        ->and((string) $cerrada->diferencia)->toBe('0.00');
});

it('se niega a cobrar sin productos', function (): void {
    expect(fn () => cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '10.00')],
        idempotencyKey: Str::uuid()->toString(),
    ))->toThrow(VentaException::class);
});

it('entrega correlativos consecutivos a ventas sucesivas', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('50.00');
    $cajero = elCajero();

    $numeros = [];

    for ($i = 0; $i < 3; $i++) {
        $numeros[] = cobrador()->cobrar(
            sesion: $sesion,
            cajero: $cajero,
            lineas: [lineaDe($variante)],
            pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
            idempotencyKey: Str::uuid()->toString(),
        )->numero;
    }

    expect($numeros)->toBe(['PRINCIPAL-000001', 'PRINCIPAL-000002', 'PRINCIPAL-000003']);
});

it('anula con motivo y usuario, sin liberar el correlativo', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('50.00');
    $cajero = elCajero();

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: $cajero,
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $anulada = cobrador()->anular($venta, $cajero, 'La clienta se arrepintió');

    expect($anulada->estado)->toBe(EstadoVenta::Anulada)
        ->and($anulada->motivo_anulacion)->toBe('La clienta se arrepintió')
        ->and($anulada->anulada_por)->toBe($cajero->id)
        // El número queda quemado: un hueco se justifica, un número repetido no.
        ->and($anulada->numero)->toBe('PRINCIPAL-000001');

    $siguiente = cobrador()->cobrar(
        sesion: $sesion,
        cajero: $cajero,
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    expect($siguiente->numero)->toBe('PRINCIPAL-000002');
});

it('exige motivo para anular', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('50.00');
    $cajero = elCajero();

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: $cajero,
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    // Anular sin motivo y sin usuario es por donde se roba.
    expect(fn () => cobrador()->anular($venta, $cajero, '   '))
        ->toThrow(VentaException::class);
});

it('la venta lleva el día REAL del cobro, no el de apertura del turno (§7.5)', function (): void {
    $sesion = turnoAbierto();
    $sesion->update(['fecha_operacion' => '2026-08-14']);
    $variante = unaVariante('50.00');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    /*
     * Hasta el 14-oct-2026 heredaba la del turno: un turno que nadie cerró
     * dejaba todas las ventas en un día viejo. Decisión de Mauricio: la
     * fecha es la del cobro; el turno solo manda en el arqueo.
     */
    expect($venta->fecha_operacion->toDateString())->toBe(Carbon::today()->toDateString());
});
