<?php

declare(strict_types=1);

use App\Domain\Exceptions\CajaException;
use App\Domain\Exceptions\VentaException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\TipoMovimiento;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Models\Cai;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\Devolucion;
use App\Models\Existencia;
use App\Models\Lote;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use App\Services\Fiscal\DeclaracionIsvService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Services\Venta\DevolverVentaService;
use App\Support\Dinero;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| DEVOLUCIONES PARCIALES (4-dic-2026)
|--------------------------------------------------------------------------
| Efectivo de la caja abierta (el arqueo lo descuenta), por línea al estante
| o dañado, y con factura sale NOTA DE CRÉDITO con su propio CAI.
|
|   3 × L 100.00 → L 300.00 · base 260.87 · ISV 39.13
|   devolver 1   → L 100.00 · base  86.96 · ISV 13.04
|   devolver 2   → L 200.00 · base 173.91 · ISV 26.09  (el resto exacto)
*/

function articuloDevolvible(string $precio = '100.00', bool $vencimiento = false): Variante
{
    $producto = Producto::create([
        'tipo_producto_id'     => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
        'categoria_id'         => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'            => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'               => 'Aceite '.Str::random(4),
        'slug'                 => 'aceite-'.Str::lower(Str::random(6)),
        'activo'               => true,
        'controla_vencimiento' => $vencimiento,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'unidad',
        'nombre_variante'     => 'Unidad',
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: [new LineaDeEntrada($variante->id, '10', '60.00', $vencimiento ? Carbon::today()->addDays(20)->toDateString() : null)],
    );

    return $variante;
}

function ventaParaDevolver(CajaSesion $turno, Variante $variante, string $cantidad = '3', string $descuento = '0', ?bool $factura = null): Venta
{
    $total = Dinero::redondear(Dinero::restar(Dinero::multiplicar($variante->precio_venta, $cantidad), $descuento));

    return cobrador()->cobrar(
        sesion: $turno,
        cajero: elCajero(),
        lineas: [new LineaDeVenta(
            varianteId: $variante->id,
            descripcion: 'Aceite Clover 1 L',
            cantidad: $cantidad,
            precioUnitario: (string) $variante->precio_venta,
            tasaIsv: '0.1500',
            costoUnitario: '0',
            descuento: $descuento,
        )],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $total)],
        idempotencyKey: Str::uuid()->toString(),
        emitirFactura: $factura,
    );
}

function devolverDe(Venta $venta, string $cantidad, bool $alEstante = true, ?string $clave = null): Devolucion
{
    $linea = $venta->lineas()->firstOrFail();

    return app(DevolverVentaService::class)->devolver(
        $venta,
        elCajero(),
        [$linea->id => ['cantidad' => $cantidad, 'al_estante' => $alEstante]],
        'Producto en mal estado',
        $clave ?? Str::uuid()->toString(),
    );
}

function existenciaDevolvible(Variante $variante): Existencia
{
    return Existencia::query()->where('variante_id', $variante->id)->firstOrFail();
}

/**
 * @param array<string, mixed> $atributos
 */
function caiDe(string $uso, array $atributos = []): Cai
{
    return Cai::create([
        'tienda_id'       => laTienda()->id,
        'codigo'          => $uso === 'factura' ? 'A1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-01' : 'B1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-02',
        'establecimiento' => '000',
        'punto_emision'   => '001',
        // Acuerdo 481-2017 del SAR: factura 01, nota de crédito 07.
        'tipo_documento'       => $uso === 'factura' ? '01' : '07',
        'uso'                  => $uso,
        'rango_desde'          => 1,
        'rango_hasta'          => 100,
        'ultimo_emitido'       => 0,
        'fecha_limite_emision' => Carbon::today()->addMonths(6)->toDateString(),
        'activo'               => true,
        ...$atributos,
    ]);
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    // Estos números son del kardex con el costo tal como se escribe. El costo
    // con ISV (10-dic-2026) tiene su archivo: DescuentoFleteYTotalTest.
    config(['pos.negocios.abarroteria.costo_con_isv' => false]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('GOLDEN · devolver en partes suma exacto la línea, con el ISV derivado del total', function (): void {
    $venta = ventaParaDevolver(turnoAbierto(), articuloDevolvible());

    $una = devolverDe($venta, '1');
    $resto = devolverDe($venta, '2');

    expect([(string) $una->total, (string) $una->base_imponible, (string) $una->isv])->toBe(['100.00', '86.96', '13.04'])
        ->and([(string) $resto->total, (string) $resto->base_imponible, (string) $resto->isv])->toBe(['200.00', '173.91', '26.09'])
        ->and(Dinero::sumar($una->total, $resto->total))->toBe(Dinero::n($venta->total))
        ->and(Dinero::redondear(Dinero::sumar($una->base_imponible, $resto->base_imponible)))->toBe((string) $venta->base_imponible);
});

it('con descuento de línea devuelve la parte de lo que de verdad se cobró', function (): void {
    // 3 × 100 − 10 = 290 → 1 de 3 = 96.67
    $venta = ventaParaDevolver(turnoAbierto(), articuloDevolvible(), descuento: '10.00');

    expect((string) devolverDe($venta, '1')->total)->toBe('96.67')
        ->and((string) devolverDe($venta, '2')->total)->toBe('193.33');
});

it('el arqueo descuenta el efectivo devuelto', function (): void {
    $turno = turnoAbierto();                                    // fondo 500
    $venta = ventaParaDevolver($turno, articuloDevolvible());  // +300 efectivo
    devolverDe($venta, '1');                                    // −100

    $cerrada = app(CerrarCajaService::class)->cerrar($turno, elCajero(), '700.00');

    expect((string) $cerrada->total_devuelto)->toBe('100.00')
        ->and($cerrada->efectivoEsperado())->toBe('700.00')
        ->and((string) $cerrada->diferencia)->toBe('0.00');
});

it('al estante vuelve al costo con que salió; dañado no vuelve', function (): void {
    $aceite = articuloDevolvible();
    $venta = ventaParaDevolver(turnoAbierto(), $aceite);   // existencia 10 → 7

    $alEstante = devolverDe($venta, '1');
    expect((string) existenciaDevolvible($aceite)->cantidad)->toBe('8.000')
        ->and((string) $alEstante->costo_repuesto)->toBe('60.00');

    $movimiento = MovimientoInventario::query()->where('tipo', TipoMovimiento::Devolucion->value)->sole();
    expect((string) $movimiento->valor)->toBe('60.00');

    $danado = devolverDe($venta, '1', alEstante: false);
    expect((string) existenciaDevolvible($aceite)->cantidad)->toBe('8.000')
        ->and((string) $danado->costo_repuesto)->toBe('0.00');
});

it('lo devuelto vuelve al lote de donde salió', function (): void {
    $leche = articuloDevolvible(vencimiento: true);
    $venta = ventaParaDevolver(turnoAbierto(), $leche, '4');

    expect((string) Lote::query()->sole()->restante)->toBe('6.000');

    devolverDe($venta, '3');

    expect((string) Lote::query()->sole()->restante)->toBe('9.000');
});

it('no devuelve más de lo que queda, ni sin caja abierta, ni anula después', function (): void {
    $turno = turnoAbierto();
    $venta = ventaParaDevolver($turno, articuloDevolvible());

    devolverDe($venta, '2');

    expect(fn () => devolverDe($venta, '2'))->toThrow(VentaException::class, 'solo se pueden devolver 1')
        ->and(fn () => cobrador()->anular($venta->refresh(), elCajero(), 'Prueba'))->toThrow(VentaException::class, 'ya tiene devoluciones');

    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '600.00');

    expect(fn () => devolverDe($venta, '1'))->toThrow(CajaException::class);
});

it('el doble clic no devuelve dos veces', function (): void {
    $venta = ventaParaDevolver(turnoAbierto(), articuloDevolvible());

    $primera = devolverDe($venta, '1', clave: 'misma-clave');
    $segunda = devolverDe($venta, '1', clave: 'misma-clave');

    expect($segunda->id)->toBe($primera->id)
        ->and(Devolucion::query()->count())->toBe(1);
});

it('venta con factura y CAI de notas de crédito: sale NOTA DE CRÉDITO de su propio rango', function (): void {
    laTienda()->update(['cai_activo' => true]);
    caiDe('factura');
    caiDe('nota_credito');

    $venta = ventaParaDevolver(turnoAbierto(), articuloDevolvible(), factura: true);
    $devolucion = devolverDe($venta, '1');

    expect($venta->numero_fiscal)->toBe('000-001-01-00000001')
        ->and($devolucion->esNotaDeCredito())->toBeTrue()
        ->and($devolucion->numero_fiscal)->toBe('000-001-07-00000001')
        ->and($devolucion->cai_codigo)->toBe('B1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-02');
});

it('con factura pero sin CAI de notas de crédito, sale constancia interna', function (): void {
    laTienda()->update(['cai_activo' => true]);
    caiDe('factura');

    $venta = ventaParaDevolver(turnoAbierto(), articuloDevolvible(), factura: true);
    $devolucion = devolverDe($venta, '1');

    expect($devolucion->esNotaDeCredito())->toBeFalse()
        ->and($devolucion->numero)->toStartWith('D-');

    $this->get(route('venta.devolucion', $devolucion))
        ->assertOk()
        ->assertSee('NO VÁLIDO PARA CRÉDITO FISCAL');
});

it('el ISV del mes resta el de las devoluciones', function (): void {
    $venta = ventaParaDevolver(turnoAbierto(), articuloDevolvible());
    devolverDe($venta, '1');

    $mes = app(DeclaracionIsvService::class)->paraMes((int) Carbon::today()->year, (int) Carbon::today()->month);

    expect($mes['isvDebito'])->toBe('39.13')
        ->and($mes['isvDevuelto'])->toBe('13.04')
        ->and($mes['aPagar'])->toBe('26.09');
});

it('desde el detalle de la venta se devuelve y se imprime', function (): void {
    $venta = ventaParaDevolver(turnoAbierto(), articuloDevolvible());

    $pantalla = Livewire::test(ViewVenta::class, ['record' => $venta->getRouteKey()])
        ->mountAction('devolver');

    // La fila ya viene armada con lo que se puede devolver: solo se escribe cuánto.
    $clave = array_key_first((array) $pantalla->get('mountedActions.0.data.lineas'));

    $pantalla->set("mountedActions.0.data.lineas.{$clave}.cantidad", '1')
        ->set('mountedActions.0.data.motivo', 'Producto en mal estado')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertDispatched('imprimir-documento');

    expect((string) Devolucion::query()->sole()->total)->toBe('100.00');
});
