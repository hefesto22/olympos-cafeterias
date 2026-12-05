<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\ValueObjects\CodigoBarras;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\ModoVenta;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Models\Cai;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Inventario\RegistrarEntradaService;
use App\Services\Venta\ArmarTicketService;
use App\Services\Venta\CobrarVentaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| LA CAJA DE UNA ABARROTERÍA (13-oct-2026)
|--------------------------------------------------------------------------
| El flujo que tiene que aguantar: la cajera escanea veinte productos
| empacados, pesa una libra y media de frijol y cobra. Sin cuadrícula de
| tarjetas, sin mouse, y con la factura o el recibo que pidió la clienta.
|
| Los helpers llevan nombres propios: Pest carga todos los archivos en el
| mismo proceso y dos funciones globales con el mismo nombre lo tumban.
*/

function unAbarrote(
    string $nombre,
    string $precio,
    string $unidad = 'Unidad',
    string $tasa = '0.1500',
    ?string $codigo = null,
): Variante {
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', $unidad)->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => $tasa,
        'controla_existencia' => false,
        'activo'              => true,
    ]);

    if ($codigo !== null) {
        CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);
    }

    return $variante;
}

/**
 * @return Testable<PuntoDeVentaPage>
 */
function laCajaDeAbarroteria(): Testable
{
    return Livewire::test(PuntoDeVentaPage::class);
}

/**
 * @param Testable<PuntoDeVentaPage> $caja
 */
function laPaginaDeAbarroteria(Testable $caja): PuntoDeVentaPage
{
    /** @var PuntoDeVentaPage $pagina */
    $pagina = $caja->instance();

    return $pagina;
}

function caiDeAbarroteria(): Cai
{
    return Cai::create([
        'tienda_id'            => laTienda()->id,
        'codigo'               => 'A1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-02',
        'establecimiento'      => '000',
        'punto_emision'        => '001',
        'tipo_documento'       => '01',
        'rango_desde'          => 1,
        'rango_hasta'          => 500,
        'ultimo_emitido'       => 0,
        'fecha_limite_emision' => Carbon::today()->addMonths(6)->toDateString(),
        'activo'               => true,
    ]);
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);

    config(['pos.negocio' => 'abarroteria']);
    laTienda()->update(['modo_venta' => ModoVenta::Escaner]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

// ── Escaneo ───────────────────────────────────────────────────────────────

it('en modo escáner no carga ninguna cuadrícula: el lector manda', function (): void {
    turnoAbierto();
    unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    laCajaDeAbarroteria()
        ->assertOk()
        ->assertSee('Escaneá y listo.')
        // La tarjeta del producto NO se dibuja: con 3,000 productos, cada
        // escaneo volvería a pintar 3,000 tarjetas (§1.5).
        ->assertDontSee('Aceite Clover 750 ml');
});

it('escanear agrega sin preguntar y deja el buscador listo para el siguiente', function (): void {
    turnoAbierto();
    unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    laCajaDeAbarroteria()
        ->call('buscar', '7421000112233')
        ->assertCount('lineas', 1)
        ->assertSet('busqueda', '')
        ->call('buscar', '7421000112233')
        // El segundo disparo suma, no duplica el renglón.
        ->assertCount('lineas', 1)
        ->assertSet('lineas.0.cantidad', '2.000');
});

it('guarda cuál código escaneó la cajera, para auditar faltantes (§8.4)', function (): void {
    turnoAbierto();
    unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    laCajaDeAbarroteria()
        ->call('buscar', '7421000112233')
        ->call('abrirCobro')
        ->call('cobrar');

    expect(Venta::query()->firstOrFail()->lineas()->firstOrFail()->codigo_barra_usado)->toBe('7421000112233');
});

it('el UPC-A de 12 dígitos se encuentra aunque el lector mande 13 (§9.F3)', function (): void {
    turnoAbierto();
    // Cargado como viene impreso en el empaque gringo: 12 dígitos.
    $variante = unAbarrote('Corn Flakes 500 g', '95.00', codigo: '038000199226');

    expect($variante->codigoPrincipal()->firstOrFail()->codigo)->toBe('0038000199226');

    laCajaDeAbarroteria()
        ->call('buscar', '0038000199226')   // el lector configurado en EAN-13
        ->call('buscar', '038000199226')    // el lector configurado en UPC-A
        ->assertCount('lineas', 1)
        ->assertSet('lineas.0.cantidad', '2.000');
});

it('un código que no existe se avisa y se limpia, para no ensuciar el siguiente', function (): void {
    turnoAbierto();

    laCajaDeAbarroteria()
        ->call('buscar', '7400000000001')
        ->assertNotified()
        ->assertSet('busqueda', '')
        ->assertCount('lineas', 0);
});

it('no vende por su código una presentación que la dueña desactivó', function (): void {
    turnoAbierto();
    $variante = unAbarrote('Sopa Maggi gallina', '12.00', codigo: '7501058611111');
    $variante->update(['activo' => false]);

    laCajaDeAbarroteria()
        ->call('buscar', '7501058611111')
        ->assertCount('lineas', 0);
});

it('ni un producto dado de baja, aunque su variante siga activa', function (): void {
    turnoAbierto();
    $variante = unAbarrote('Sopa Maggi res', '12.00', codigo: '7501058622222');
    $variante->producto->update(['activo' => false]);

    laCajaDeAbarroteria()
        ->call('buscar', '7501058622222')
        ->assertCount('lineas', 0);
});

// ── Cantidad antes del producto: 3* y 1.5* ───────────────────────────────

it('3* pegado al código agrega tres de una vez', function (): void {
    turnoAbierto();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '3*7421001234560')
        ->assertSet('lineas.0.cantidad', '3.000')
        ->assertSet('cantidadPendiente', null);
});

it('3* solo queda esperando y el siguiente escaneo la usa', function (): void {
    turnoAbierto();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '3*')
        ->assertSet('cantidadPendiente', '3.000')
        ->assertCount('lineas', 0)
        ->call('buscar', '7421001234560')
        ->assertSet('lineas.0.cantidad', '3.000')
        ->assertSet('cantidadPendiente', null);
});

it('Esc cancela la cantidad que quedó esperando', function (): void {
    turnoAbierto();

    laCajaDeAbarroteria()
        ->call('buscar', '3*')
        ->call('escapar')
        ->assertSet('cantidadPendiente', null);
});

it('libra y media de frijol: 1.5* y el nombre', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo', '18.00', unidad: 'Libra', tasa: '0.0000');

    $caja = laCajaDeAbarroteria()->call('buscar', '1.5*frijol rojo');

    $caja->assertSet('lineas.0.cantidad', '1.500');

    expect(laPaginaDeAbarroteria($caja)->totalDeLinea(0))->toBe('27.00');
});

it('acepta coma decimal: en muchas laptops el punto del teclado numérico escribe coma', function (): void {
    turnoAbierto();
    unAbarrote('Queso seco', '70.00', unidad: 'Libra', tasa: '0.0000', codigo: '2000000000015');

    laCajaDeAbarroteria()
        ->call('buscar', '0,75*2000000000015')
        ->assertSet('lineas.0.cantidad', '0.750');
});

it('no deja vender media Coca: la unidad entera no se parte', function (): void {
    turnoAbierto();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '1.5*7421001234560')
        ->assertNotified()
        ->assertCount('lineas', 0)
        ->assertSet('cantidadPendiente', null);
});

it('una cantidad en cero se rechaza antes de buscar nada', function (): void {
    turnoAbierto();

    laCajaDeAbarroteria()
        ->call('buscar', '0*7421001234560')
        ->assertNotified()
        ->assertSet('cantidadPendiente', null);
});

// ── Corregir la cantidad escribiendo en la línea ─────────────────────────

it('la cantidad se corrige escribiendo encima, con decimales si es por libra', function (): void {
    turnoAbierto();
    unAbarrote('Arroz Progreso', '16.00', unidad: 'Libra', tasa: '0.0000', codigo: '2000000000022');

    laCajaDeAbarroteria()
        ->call('buscar', '2000000000022')
        ->call('fijarCantidad', 0, '2.25')
        ->assertSet('lineas.0.cantidad', '2.250');
});

it('en una línea por unidad rechaza decimales y deja la cantidad como estaba', function (): void {
    turnoAbierto();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '7421001234560')
        ->call('fijarCantidad', 0, '2.5')
        ->assertNotified()
        ->assertSet('lineas.0.cantidad', '1.000')
        ->call('fijarCantidad', 0, '12')
        ->assertSet('lineas.0.cantidad', '12.000');
});

it('escribir 0 en la línea la quita: es lo que quiso decir', function (): void {
    turnoAbierto();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '7421001234560')
        ->call('fijarCantidad', 0, '0')
        ->assertCount('lineas', 0);
});

it('basura en la cantidad no rompe la línea', function (): void {
    turnoAbierto();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '7421001234560')
        ->call('fijarCantidad', 0, 'dos')
        ->assertNotified()
        ->assertSet('lineas.0.cantidad', '1.000');
});

// ── Búsqueda por nombre ───────────────────────────────────────────────────

it('busca por todas las palabras, en cualquier orden', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo de seda', '18.00', unidad: 'Libra');
    unAbarrote('Frijol negro', '20.00', unidad: 'Libra');
    unAbarrote('Arroz rojo', '16.00', unidad: 'Libra');

    $caja = laCajaDeAbarroteria()->call('filtrar', 'rojo frijol');

    $nombres = array_column(laPaginaDeAbarroteria($caja)->resultados(), 'nombre');

    expect($nombres)->toBe(['Frijol rojo de seda']);
});

it('con una sola coincidencia, Enter la agrega', function (): void {
    turnoAbierto();
    unAbarrote('Frijol negro', '20.00', unidad: 'Libra');

    laCajaDeAbarroteria()
        ->call('buscar', 'frijol negro')
        ->assertCount('lineas', 1);
});

it('con varias, deja la lista para elegir y no adivina', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo', '18.00', unidad: 'Libra');
    unAbarrote('Frijol negro', '20.00', unidad: 'Libra');

    laCajaDeAbarroteria()
        ->call('buscar', 'frijol')
        ->assertCount('lineas', 0)
        ->assertSet('busqueda', 'frijol')
        ->assertSee('Frijol rojo')
        ->assertSee('Frijol negro');
});

it('Esc cierra la lista flotante y deja el buscador listo, sin tocar el carrito', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo', '18.00', unidad: 'Libra');
    unAbarrote('Frijol negro', '20.00', unidad: 'Libra');
    unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    laCajaDeAbarroteria()
        ->call('buscar', '7421000112233')
        ->call('buscar', 'frijol')
        ->assertSee('Frijol negro')
        ->call('escapar')
        ->assertSet('busqueda', '')
        ->assertDispatched('buscador-limpio')
        ->assertCount('lineas', 1)
        ->assertDontSee('Frijol negro');
});

it('el carrito del modo escáner muestra el total grande y cuántos productos lleva', function (): void {
    turnoAbierto();
    unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    laCajaDeAbarroteria()
        ->call('buscar', '7421000112233')
        ->call('buscar', '7421000112233')
        ->assertSee('Total a cobrar')
        ->assertSee('1 producto')
        ->assertSee('L 136.00')
        ->assertDontSee('Escaneá y listo.');
});

it('en la caja «frijoles» también encuentra el frijol', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo', '18.00', unidad: 'Libra');

    laCajaDeAbarroteria()
        ->call('buscar', 'frijoles')
        ->assertCount('lineas', 1);
});

it('la línea que tocó el escaneo queda resaltada, aunque sea una vieja', function (): void {
    turnoAbierto();
    unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '7421000112233')
        ->assertSet('resaltada', 0)
        ->call('buscar', '7421001234560')
        ->assertSet('resaltada', 1)
        // Otra vez el aceite: sube su línea y el resaltado vuelve a ella.
        ->call('buscar', '7421000112233')
        ->assertSet('resaltada', 0)
        ->assertSet('lineas.0.cantidad', '2.000')
        ->call('quitar', 0)
        ->assertSet('resaltada', null);
});

it('avisa en la línea que el sistema no tiene suficiente, antes de cobrar', function (): void {
    // 14-oct-2026: "deja vender y avisa". El aviso va en la línea, no después.
    turnoAbierto();
    laTienda()->update(['permitir_existencia_negativa' => true]);
    $aceite = unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');
    $aceite->update(['controla_existencia' => true]);
    app(RegistrarEntradaService::class)->registrar(laTienda(), elCajero(), Carbon::today(), [new LineaDeEntrada($aceite->id, '2', '50.00')]);

    laCajaDeAbarroteria()
        ->call('buscar', '3*7421000112233')
        ->assertSee('El sistema dice que hay 2 unidades: se vende igual');
});

it('si la tienda no vende sin existencia, lo que no alcanza no entra al carrito (5-dic-2026)', function (): void {
    turnoAbierto();
    laTienda()->update(['permitir_existencia_negativa' => false]);
    $aceite = unAbarrote('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');
    $aceite->update(['controla_existencia' => true]);
    app(RegistrarEntradaService::class)->registrar(laTienda(), elCajero(), Carbon::today(), [new LineaDeEntrada($aceite->id, '2', '50.00')]);

    // Pide 3 y hay 2: no se agrega y se avisa cuánto hay.
    $caja = laCajaDeAbarroteria()
        ->call('buscar', '3*7421000112233')
        ->assertCount('lineas', 0)
        ->assertNotified();

    // Con lo que hay, entra; y de ahí no sube.
    $caja->call('buscar', '2*7421000112233')
        ->assertSet('lineas.0.cantidad', '2.000')
        ->call('sumarCantidad', 0, 1)
        ->assertSet('lineas.0.cantidad', '2.000')
        ->call('fijarCantidad', 0, '5')
        ->assertSet('lineas.0.cantidad', '2.000')
        ->call('buscar', '7421000112233')
        ->assertSet('lineas.0.cantidad', '2.000');

    expect(laPaginaDeAbarroteria($caja)->avisosDeExistencia())->toBe([]);
});

it('la abarrotería nace sin vender lo que el sistema dice que no hay', function (): void {
    expect(config('pos.negocios.abarroteria.tienda.permitir_existencia_negativa'))->toBeFalse();
});

it('sugiere con qué billete paga: exacto y los redondeos de arriba', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo', '18.00', unidad: 'Libra', tasa: '0.0000');

    // 3 libras = L 54.00 → exacto, 60, 100, 200, 500.
    $caja = laCajaDeAbarroteria()->call('buscar', '3*frijol');

    expect(laPaginaDeAbarroteria($caja)->billetesSugeridos())->toBe(['54.00', '60.00', '100.00', '200.00', '500.00']);

    $caja->call('abrirCobro')
        ->assertSee('Exacto')
        ->set('efectivo', '100.00')
        ->assertSee('L 46.00');
});

it('con un total redondo no repite el monto: después del exacto van los billetes de arriba', function (): void {
    turnoAbierto();
    unAbarrote('Aceite Clover 750 ml', '100.00', codigo: '7421000112233', tasa: '0.0000');

    $caja = laCajaDeAbarroteria()->call('buscar', '7421000112233');

    expect(laPaginaDeAbarroteria($caja)->billetesSugeridos())->toBe(['100.00', '200.00', '500.00', '1000.00']);
});

it('con la caja abierta, el encabezado lo dice', function (): void {
    turnoAbierto();

    laCajaDeAbarroteria()->assertSee('Caja 1 abierta');
});

it('muestra a lo sumo doce: la lista es para elegir, no para recorrer el inventario', function (): void {
    turnoAbierto();

    foreach (range(1, 15) as $i) {
        unAbarrote("Galleta surtida {$i}", '10.00');
    }

    $caja = laCajaDeAbarroteria()->call('filtrar', 'galleta');

    expect(laPaginaDeAbarroteria($caja)->resultados())->toHaveCount(12);
});

it('no ofrece lo que está dado de baja', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo', '18.00', unidad: 'Libra')->update(['activo' => false]);

    $caja = laCajaDeAbarroteria()->call('filtrar', 'frijol');

    expect(laPaginaDeAbarroteria($caja)->resultados())->toBe([]);
});

// ── Totales con lo exento separado ────────────────────────────────────────

it('lo exento no se suma a la base imponible en pantalla', function (): void {
    turnoAbierto();
    unAbarrote('Frijol rojo', '18.00', unidad: 'Libra', tasa: '0.0000', codigo: '2000000000039');
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    $caja = laCajaDeAbarroteria()
        ->call('buscar', '2*2000000000039')
        ->call('buscar', '7421001234560');

    $totales = laPaginaDeAbarroteria($caja)->totales();

    expect($totales['exento'])->toBe('36.00')
        ->and($totales['base'])->toBe('21.74')
        ->and($totales['isv'])->toBe('3.26')
        ->and($totales['total'])->toBe('61.00');
});

// ── Factura con CAI o recibo, venta por venta ─────────────────────────────

it('con factura a pedido, el cobro arranca en recibo y no gasta número del CAI', function (): void {
    turnoAbierto();
    laTienda()->update(['cai_activo' => true, 'factura_a_pedido' => true]);
    caiDeAbarroteria();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '7421001234560')
        ->call('abrirCobro')
        ->assertSet('documento', 'recibo')
        ->call('cobrar');

    $venta = Venta::query()->firstOrFail();

    expect($venta->esFiscal())->toBeFalse()
        ->and(Cai::query()->firstOrFail()->ultimo_emitido)->toBe(0);
});

it('si la clienta pide factura, sale con número del CAI', function (): void {
    turnoAbierto();
    laTienda()->update(['cai_activo' => true, 'factura_a_pedido' => true]);
    caiDeAbarroteria();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '7421001234560')
        ->call('abrirCobro')
        ->call('elegirDocumento', 'factura')
        ->call('cobrar');

    expect(Venta::query()->firstOrFail()->numero_fiscal)->toBe('000-001-01-00000001');
});

it('dar el RTN pasa a factura: quien da su RTN quiere crédito fiscal', function (): void {
    turnoAbierto();
    laTienda()->update(['cai_activo' => true, 'factura_a_pedido' => true]);

    laCajaDeAbarroteria()
        ->set('documento', 'recibo')
        ->call('elegirTipoCliente', 'rtn')
        ->assertSet('documento', 'factura')
        // Y volver a recibo regresa a consumidor final.
        ->call('elegirDocumento', 'recibo')
        ->assertSet('tipoCliente', 'final');
});

it('sin factura a pedido no hay nada que elegir: con CAI todo es factura', function (): void {
    turnoAbierto();
    laTienda()->update(['cai_activo' => true, 'factura_a_pedido' => false]);
    caiDeAbarroteria();
    unAbarrote('Coca-Cola 600 ml', '25.00', codigo: '7421001234560');

    laCajaDeAbarroteria()
        ->call('buscar', '7421001234560')
        ->call('abrirCobro')
        ->assertSet('documento', 'factura')
        // Una llamada inventada desde el navegador tampoco lo cambia.
        ->call('elegirDocumento', 'recibo')
        ->assertSet('documento', 'factura')
        ->call('cobrar');

    expect(Venta::query()->firstOrFail()->esFiscal())->toBeTrue();
});

it('decide quién gasta un número del CAI', function (bool $cai, bool $aPedido, ?bool $pidio, bool $esperado): void {
    $tienda = new Tienda(['cai_activo' => $cai, 'factura_a_pedido' => $aPedido]);

    expect(CobrarVentaService::emiteFactura($tienda, $pidio))->toBe($esperado);
})->with([
    'sin CAI nunca'                    => [false, false, true, false],
    'sin CAI ni aunque la pida'        => [false, true, true, false],
    'con CAI y sin elegir: siempre'    => [true, false, false, true],
    'a pedido: recibo'                 => [true, true, false, false],
    'a pedido: factura'                => [true, true, true, true],
    'a pedido sin decir nada: factura' => [true, true, null, true],
]);

// ── El papel ──────────────────────────────────────────────────────────────

/**
 * Frijol exento, Coca al 15 % y cerveza al 18 %: las tres tasas en una venta.
 */
function ventaDeTresTasas(): Venta
{
    $frijol = unAbarrote('Frijol rojo', '18.00', unidad: 'Libra', tasa: '0.0000');
    $coca = unAbarrote('Coca-Cola 600 ml', '25.00');
    $cerveza = unAbarrote('Cerveza Salva Vida', '40.00', tasa: '0.1800');

    $linea = static fn (Variante $v, string $cantidad, string $tasa): LineaDeVenta => new LineaDeVenta(
        varianteId: $v->id,
        descripcion: $v->producto->nombre,
        cantidad: $cantidad,
        precioUnitario: (string) $v->precio_venta,
        tasaIsv: $tasa,
    );

    return cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [$linea($frijol, '2', '0.0000'), $linea($coca, '1', '0.1500'), $linea($cerveza, '1', '0.1800')],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '101.00')],
        idempotencyKey: Str::uuid()->toString(),
    );
}

it('desglosa exento, gravado e ISV por tasa, al centavo', function (): void {
    $venta = ventaDeTresTasas();

    /*
     * A mano:
     *   frijol   2 × 18.00 = 36.00 exento
     *   Coca     25.00 / 1.15 = 21.74 base · 3.26 ISV
     *   cerveza  40.00 / 1.18 = 33.90 base · 6.10 ISV
     *   total    101.00 = 36.00 + 21.74 + 3.26 + 33.90 + 6.10
     */
    $desglose = ArmarTicketService::desglose($venta);

    expect($desglose['exento'])->toBe('36.00')
        ->and($desglose['gravado'])->toBe('55.64')
        ->and($desglose['exonerado'])->toBe('0.00')
        ->and($desglose['tasas'])->toBe([
            ['porcentaje' => '15', 'base' => '21.74', 'isv' => '3.26'],
            ['porcentaje' => '18', 'base' => '33.90', 'isv' => '6.10'],
        ])
        ->and((string) $venta->total)->toBe('101.00');
});

it('la factura imprime el desglose completo que pide el SAR', function (): void {
    laTienda()->update(['cai_activo' => true]);
    caiDeAbarroteria();

    $venta = ventaDeTresTasas();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('Importe exonerado')
        ->assertSee('Importe exento')
        ->assertSee('Importe gravado 15%')
        ->assertSee('Importe gravado 18%')
        ->assertSee('ISV 15%')
        ->assertSee('ISV 18%')
        ->assertSee('36.00')
        ->assertSee('33.90')
        ->assertSee('6.10')
        // 2 libras, no "2.000".
        ->assertSee('2 x 18.00');
});

it('en el ticket interno lo exento va aparte y fuera de la base', function (): void {
    $venta = ventaDeTresTasas();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('Importe exento')
        ->assertSee('Base imponible')
        ->assertSee('55.64')
        ->assertSee('NO VÁLIDO PARA CRÉDITO FISCAL');
});

it('el ticket imprime la libra y media como 1.5, no como 1', function (): void {
    $frijol = unAbarrote('Frijol rojo', '18.00', unidad: 'Libra', tasa: '0.0000');

    $venta = cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [new LineaDeVenta($frijol->id, 'Frijol rojo', '1.5', '18.00', '0.0000')],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '27.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('1.5 x 18.00')
        ->assertSee('27.00');
});

// ── Reglas del código de barras (§9.F) ───────────────────────────────────

it('calcula el dígito verificador GS1 del EAN-13', function (): void {
    // 7501031311309 es un EAN-13 válido conocido.
    expect(CodigoBarras::digitoVerificador('750103131130'))->toBe(9)
        ->and(CodigoBarras::esEan13Valido('7501031311309'))->toBeTrue()
        ->and(CodigoBarras::esEan13Valido('7501031311308'))->toBeFalse()
        // Un UPC-A es un EAN-13 con un 0 adelante y el MISMO verificador.
        ->and(CodigoBarras::esEan13Valido(CodigoBarras::normalizar('036000291452')))->toBeTrue();
});

it('normaliza espacios y saltos que manda el lector', function (): void {
    expect(CodigoBarras::normalizar(" 7501031311309\n"))->toBe('7501031311309')
        ->and(CodigoBarras::normalizar('ABC-123'))->toBe('ABC-123');
});
