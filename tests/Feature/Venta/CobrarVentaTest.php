<?php

declare(strict_types=1);

use App\Domain\Exceptions\VentaException;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Venta\CobrarVentaService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| COBRAR UNA VENTA
|--------------------------------------------------------------------------
| Acá se junta todo: el correlativo con lock, los snapshots congelados, la
| idempotencia contra el doble clic y la validación del vuelto. Es el punto
| donde el sistema toca dinero de verdad.
*/

function laTienda(): Tienda
{
    return Tienda::query()->firstOrFail();
}

function elCajero(): User
{
    return User::factory()->create();
}

function turnoAbierto(): CajaSesion
{
    // Los correlativos ya los dejó configurados TiendaSeeder: instalar una
    // tienda tiene que dejarla lista para vender. El test verifica el número
    // que produce una instalación REAL, no uno inventado acá.
    return app(AbrirCajaService::class)->abrir(laTienda(), elCajero(), '500.00');
}

function unaVariante(string $precio = '55.00', string $costo = '15.0000'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'bebida-caliente')->firstOrFail()->id,
        'categoria_id'     => Categoria::firstOrFail()->id,
        'unidad_id'        => Unidad::firstOrFail()->id,
        'nombre'           => 'Latte '.Str::random(4),
        'slug'             => Str::slug('latte-'.Str::random(6)),
        'activo'           => true,
    ]);

    return Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => $costo,
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
    ]);
}

/**
 * @param array<int, array{nombre: string, precio_extra: string}> $modificadores
 */
function lineaDe(Variante $v, string $cantidad = '1', array $modificadores = []): LineaDeVenta
{
    return new LineaDeVenta(
        varianteId: $v->id,
        descripcion: 'Latte 12 oz',
        cantidad: $cantidad,
        precioUnitario: (string) $v->precio_venta,
        tasaIsv: (string) $v->tasa_isv,
        costoUnitario: (string) $v->costo,
        modificadores: $modificadores,
    );
}

function cobrador(): CobrarVentaService
{
    return app(CobrarVentaService::class);
}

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

it('la venta hereda la fecha de operación de la caja, no del reloj (§7.5)', function (): void {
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

    // Si la cafetería cierra a la 1 am, esa venta es del día que abrió el turno.
    expect($venta->fecha_operacion->toDateString())->toBe('2026-08-14');
});
