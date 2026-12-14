<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Enums\ModoVenta;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\Dinero;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| GANANCIA Y CÓDIGO POR PRESENTACIÓN (5-dic-2026)
|--------------------------------------------------------------------------
| "El costo es el mismo para todos, se calcula en automático ya que se vende
| por libra; lo que cambia es el margen de cada presentación: si compra la
| arroba o el quintal quizás no sea el 20 % sino el 18 o el 15".
|
| "El código de barras debería ser el mismo, ya que es un solo producto con
| sus presentaciones".
|
|   Frijol rojo · libra L 15 de costo · ganancia 20 % · exento
|     Libra    costo L 15.00     → sugerido L 18.00
|     Arroba   costo L 375.00    → sugerido L 450.00   (25 libras, 20 %)
|     Quintal  costo L 1,500.00  → sugerido L 1,725.00 (100 libras, 15 %)
*/

function gpCodigoLibra(): string
{
    return '0200000000035';
}

function gpValor(string $valor): int
{
    $atributo = Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'granel'))
        ->where('nombre', 'Presentación')
        ->firstOrFail();

    return (int) AtributoValor::query()->where('atributo_id', $atributo->id)->where('valor', $valor)->value('id');
}

/**
 * Frijol por libra, arroba y quintal. Solo la libra lleva código: la arroba
 * y el quintal lo comparten. `$conMercaderia` le registra 500 libras a L 15.
 */
function gpFrijol(bool $conMercaderia = true, ?string $gananciaQuintal = null): Producto
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'granel')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'frijoles')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Libra')->firstOrFail()->id,
        'nombre'           => 'Frijol rojo',
        'slug'             => 'frijol-rojo-'.Str::lower(Str::random(4)),
        'activo'           => true,
        'ganancia'         => '20',
    ]);

    $libra = (string) gpValor('Libra');
    $fila = static fn (string $valor, string $precio, array $extra = []): array => [
        'clave'               => (string) gpValor($valor),
        'valores'             => [gpValor($valor)],
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.0000',
        'controla_existencia' => true,
        'activo'              => true,
        ...$extra,
    ];

    app(GuardarMatrizVariantesService::class)->guardar($producto, [
        $fila('Libra', '18.00', ['codigo' => gpCodigoLibra(), 'base' => null]),
        $fila('Arroba', '425.00', ['codigo' => '', 'base' => $libra, 'factor_base' => '25']),
        $fila('Quintal', '1650.00', ['codigo' => '', 'base' => $libra, 'factor_base' => '100', 'ganancia' => $gananciaQuintal]),
    ]);

    if ($conMercaderia) {
        app(RegistrarEntradaService::class)->registrar(
            tienda: laTienda(),
            usuario: elCajero(),
            fecha: Carbon::today(),
            lineas: [new LineaDeEntrada(gpPresentacion($producto, 'Libra')->id, '500', '15.00')],
        );
    }

    return $producto;
}

/**
 * Un artículo empacado de una sola presentación, con su código y sin
 * inventario (para que la caja no lo frene por existencia).
 */
function gpArticulo(string $nombre, string $precio, string $codigo): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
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
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);

    return $variante;
}

function gpPresentacion(Producto $producto, string $valor): Variante
{
    return Variante::query()
        ->where('producto_id', $producto->id)
        ->where('clave_atributos', (string) gpValor($valor))
        ->firstOrFail();
}

/**
 * @param Testable<EditProducto> $pantalla
 */
function gpFila(Testable $pantalla, string $nombre): string
{
    foreach ($pantalla->get('data.matriz') as $clave => $fila) {
        if (($fila['nombre'] ?? null) === $nombre) {
            return (string) $clave;
        }
    }

    throw new RuntimeException("No hay fila «{$nombre}» en la matriz.");
}

/**
 * @return Testable<EditProducto>
 */
function gpEditar(Producto $producto): Testable
{
    return Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()]);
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

// ── El formulario del producto ───────────────────────────────────────────

it('el costo de la arroba y el quintal sale de la libra: no se escribe', function (): void {
    $pantalla = gpEditar(gpFrijol());

    $libra = $pantalla->get('data.matriz.'.gpFila($pantalla, 'Libra'));
    $arroba = $pantalla->get('data.matriz.'.gpFila($pantalla, 'Arroba'));
    $quintal = $pantalla->get('data.matriz.'.gpFila($pantalla, 'Quintal'));

    // El campo es numérico: Filament lo guarda como número; se compara al
    // centavo con bcmath (§8.3 #1).
    expect(Dinero::redondear($libra['costo']))->toBe('15.00')
        ->and($libra['costo_fijo'])->toBeTrue()
        ->and(Dinero::redondear($arroba['costo']))->toBe('375.00')
        ->and(Dinero::redondear($quintal['costo']))->toBe('1500.00');

    $pantalla->assertSee('Promedio del inventario')
        ->assertSee('Libra × 25')
        ->assertSee('L 1,500.00');
});

it('cambiar cuántas trae recalcula el costo del empaque', function (): void {
    $pantalla = gpEditar(gpFrijol());
    $arroba = gpFila($pantalla, 'Arroba');

    $pantalla->set("data.matriz.{$arroba}.factor_base", '50');

    expect(Dinero::redondear($pantalla->get("data.matriz.{$arroba}.costo")))->toBe('750.00');
});

it('sin mercadería todavía, el costo de la libra se escribe y los empaques lo siguen', function (): void {
    $pantalla = gpEditar(gpFrijol(conMercaderia: false));
    $libra = gpFila($pantalla, 'Libra');

    expect($pantalla->get("data.matriz.{$libra}.costo_fijo"))->toBeFalse();

    // Exento: el costo con ISV es el costo (10-dic-2026). Se escribe una
    // vez, arriba (14-dic-2026).
    $pantalla->set('data.costo_unidad', '16');

    expect(Dinero::redondear($pantalla->get('data.matriz.'.gpFila($pantalla, 'Arroba').'.costo')))->toBe('400.00')
        ->and(Dinero::redondear($pantalla->get('data.matriz.'.gpFila($pantalla, 'Quintal').'.costo')))->toBe('1600.00');
});

it('el costo inicial se escribe con ISV y se guarda sin él (10-dic-2026)', function (): void {
    $producto = gpFrijol(conMercaderia: false);
    $pantalla = gpEditar($producto);
    $libra = gpFila($pantalla, 'Libra');

    // 17.25 con ISV ÷ 1.15 = 15.00; la arroba, 15 × 25 = 375.00 (431.25 con
    // ISV); la libra con 20 %: 15 × 1.20 × 1.15 = 20.70 → al lempira, 21.00.
    $pantalla->set('data.tasa_isv_general', '0.1500')
        ->set('data.costo_unidad', '17.25')
        ->assertSee('con ISV')
        ->assertSee('L 431.25');

    expect(Dinero::redondear($pantalla->get("data.matriz.{$libra}.costo")))->toBe('15.00')
        ->and(Dinero::redondear($pantalla->get('data.matriz.'.gpFila($pantalla, 'Arroba').'.costo')))->toBe('375.00')
        ->and(Dinero::redondear($pantalla->get("data.matriz.{$libra}.precio_venta")))->toBe('21.00');

    $pantalla->call('save')->assertHasNoFormErrors();

    expect((string) gpPresentacion($producto, 'Libra')->refresh()->costo)->toBe('15.0000');

    $otraVez = gpEditar($producto);
    $otraVez->assertSet('data.matriz.'.gpFila($otraVez, 'Libra').'.costo_isv', '17.25')
        ->assertSet('data.costo_unidad', '17.25');
});

it('cada presentación tiene su ganancia; la vacía muestra la de la unidad (14-dic-2026)', function (): void {
    $pantalla = gpEditar(gpFrijol(gananciaQuintal: '15'));
    $quintal = gpFila($pantalla, 'Quintal');
    $arroba = gpFila($pantalla, 'Arroba');

    // El quintal con la suya; la arroba vacía, con la del producto de guía.
    expect(Dinero::comparar((string) $pantalla->get("data.matriz.{$quintal}.ganancia"), '15'))->toBe(0)
        ->and($pantalla->get("data.matriz.{$arroba}.ganancia"))->toBeNull();

    $pantalla->assertSeeHtml('placeholder="20"')
        ->assertSee('Ganancia %');

    // Cambiar la de la arroba no toca la del quintal: 375 × 1.18 = 442.50 → 443.
    $pantalla->set("data.matriz.{$arroba}.ganancia", '18');

    expect(Dinero::redondear($pantalla->get("data.matriz.{$arroba}.precio_venta")))->toBe('443.00')
        ->and(Dinero::redondear($pantalla->get("data.matriz.{$quintal}.precio_venta")))->toBe('1725.00');
});

it('la ganancia que se escribe en una fila recalcula solo el precio de esa fila', function (): void {
    $pantalla = gpEditar(gpFrijol());
    $arroba = gpFila($pantalla, 'Arroba');

    // 375 × 1.18 = 442.50 → cerrado al lempira, 443.00 (6-dic-2026): con
    // ganancia %, el precio va solo (5-dic-2026).
    $pantalla->set("data.matriz.{$arroba}.ganancia", '18');

    expect(Dinero::redondear($pantalla->get("data.matriz.{$arroba}.precio_venta")))->toBe('443.00')
        ->and(Dinero::redondear($pantalla->get('data.matriz.'.gpFila($pantalla, 'Libra').'.precio_venta')))->toBe('18.00');
});

it('cambiar la ganancia general recalcula los precios; la presentación con la suya no cambia', function (): void {
    $pantalla = gpEditar(gpFrijol(gananciaQuintal: '15'));

    // Libra 15 × 1.10 = 16.50 → 17 · Arroba 375 × 1.10 = 412.50 → 413
    // (al lempira, .50 sube) · Quintal sigue con su 15 %: 1,500 × 1.15 =
    // 1,725.00.
    $pantalla->set('data.ganancia', '10');

    expect(Dinero::redondear($pantalla->get('data.matriz.'.gpFila($pantalla, 'Libra').'.precio_venta')))->toBe('17.00')
        ->and(Dinero::redondear($pantalla->get('data.matriz.'.gpFila($pantalla, 'Arroba').'.precio_venta')))->toBe('413.00')
        ->and(Dinero::redondear($pantalla->get('data.matriz.'.gpFila($pantalla, 'Quintal').'.precio_venta')))->toBe('1725.00');
});

it('sin ganancia % el precio no se toca: se cambia a mano', function (): void {
    $producto = gpFrijol(conMercaderia: false);
    $producto->update(['ganancia' => null]);
    $pantalla = gpEditar($producto);
    $libra = gpFila($pantalla, 'Libra');

    $pantalla->set("data.matriz.{$libra}.costo", '16');

    expect(Dinero::redondear($pantalla->get("data.matriz.{$libra}.precio_venta")))->toBe('18.00');
});

it('la libra con mercadería muestra el promedio y no deja escribir el costo', function (): void {
    gpEditar(gpFrijol())
        ->assertSee('Promedio del inventario')
        ->assertSee('Es el promedio del inventario: cambia con cada entrada.')
        ->assertFormFieldDisabled('costo_unidad');
});

it('guarda la ganancia de cada presentación; vacía usa la del producto', function (): void {
    $producto = gpFrijol();
    $pantalla = gpEditar($producto);

    $pantalla->set('data.matriz.'.gpFila($pantalla, 'Quintal').'.ganancia', '15')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(gpPresentacion($producto, 'Quintal')->ganancia)->toBe('15.00')
        ->and(gpPresentacion($producto, 'Arroba')->ganancia)->toBeNull()
        ->and($producto->refresh()->ganancia)->toBe('20.00');
});

it('el ISV se elige una vez para todo el producto', function (): void {
    $producto = gpFrijol();

    gpEditar($producto)
        ->assertSet('data.tasa_isv_general', '0.0000')
        ->set('data.tasa_isv_general', '0.1500')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Variante::query()->where('producto_id', $producto->id)->pluck('tasa_isv')->unique()->values()->all())
        ->toBe(['0.1500']);
});

it('el código se registra una vez, en el producto, y no sale en cada presentación', function (): void {
    $producto = gpFrijol();

    gpEditar($producto)
        ->assertSet('data.codigo_producto', gpCodigoLibra())
        ->assertDontSee('El de Libra')
        ->set('data.codigo_producto', '0200000000042')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(gpPresentacion($producto, 'Libra')->codigoPrincipal()->value('codigo'))->toBe('0200000000042')
        // El de antes queda de secundario: la etiqueta vieja sigue escaneando.
        ->and(CodigoBarra::query()->where('codigo', gpCodigoLibra())->value('variante_id'))->toBe(gpPresentacion($producto, 'Libra')->id);
});

it('la arroba con código propio lo muestra en su fila; borrado, pasa a secundario y comparte el del producto', function (): void {
    // 6-dic-2026: la caja de un sabor trae su código por fuera, así que el
    // empaque puede tener el suyo. Vacío = usa el del producto y la caja pregunta.
    $producto = gpFrijol();
    $arroba = gpPresentacion($producto, 'Arroba');
    CodigoBarra::create(['variante_id' => $arroba->id, 'codigo' => '0200000000059', 'es_principal' => true]);

    $pantalla = gpEditar($producto);
    $fila = gpFila($pantalla, 'Arroba');

    $pantalla->assertSet("data.matriz.{$fila}.codigo", '0200000000059')
        ->set("data.matriz.{$fila}.codigo", '')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($arroba->codigoPrincipal()->exists())->toBeFalse()
        ->and(CodigoBarra::query()->where('codigo', '0200000000059')->value('variante_id'))->toBe($arroba->id)
        ->and(gpPresentacion($producto, 'Libra')->empaquesSinCodigoPropio()->count())->toBe(2);
});

it('el código del producto que ya tiene otro producto se rechaza diciendo cuál', function (): void {
    $producto = gpFrijol();
    gpArticulo('Aceite Clover 750 ml', '68.00', '7421000112233');

    gpEditar($producto)
        ->set('data.codigo_producto', '7421000112233')
        ->call('save')
        ->assertHasFormErrors(['codigo_producto']);
});

// ── La caja ──────────────────────────────────────────────────────────────

it('escanear el código de la libra pregunta la presentación, con la libra primero', function (): void {
    turnoAbierto();
    gpFrijol();

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', gpCodigoLibra())
        ->assertSet('lineas', [])
        ->assertSee('¿Qué presentación?')
        ->assertSee('trae 100 libras');

    expect(array_column($caja->get('presentaciones.opciones'), 'nombre'))->toBe(['Libra', 'Arroba', 'Quintal']);
});

it('Enter agrega la marcada y el número elige otra', function (): void {
    turnoAbierto();
    $producto = gpFrijol();

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', gpCodigoLibra())
        ->call('elegirPresentacion', 0)
        ->assertSet('presentaciones', null)
        ->call('buscar', gpCodigoLibra())
        ->call('elegirPresentacion', 2);

    $lineas = $caja->get('lineas');

    expect(array_column($lineas, 'variante_id'))->toBe([gpPresentacion($producto, 'Libra')->id, gpPresentacion($producto, 'Quintal')->id])
        ->and($lineas[1]['precio'])->toBe('1650.00')
        // Quedó cuál código se escaneó, para auditar faltantes (§8.4).
        ->and($lineas[1]['codigo'])->toBe(gpCodigoLibra());
});

it('el quintal se vende entero y por bulto, no por libra', function (): void {
    turnoAbierto();
    gpFrijol();

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', gpCodigoLibra())
        ->call('elegirPresentacion', 2);

    expect($caja->get('lineas')[0]['unidad'])->toBe('')
        ->and($caja->get('lineas')[0]['fraccion'])->toBeFalse();

    $caja->call('buscar', '1.5*'.gpCodigoLibra())
        ->call('elegirPresentacion', 2)
        ->assertNotified();

    expect($caja->get('lineas')[0]['cantidad'])->toBe('1.000');
});

it('Esc cancela sin agregar nada', function (): void {
    turnoAbierto();
    gpFrijol();

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '3*'.gpCodigoLibra())
        ->call('escapar')
        ->assertSet('presentaciones', null)
        ->assertSet('cantidadPendiente', null)
        ->assertSet('lineas', []);
});

it('el 3* de antes del código va a la presentación que se elija', function (): void {
    turnoAbierto();
    $producto = gpFrijol();

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '3*'.gpCodigoLibra())
        ->call('elegirPresentacion', 1);

    expect($caja->get('lineas')[0]['variante_id'])->toBe(gpPresentacion($producto, 'Arroba')->id)
        ->and($caja->get('lineas')[0]['cantidad'])->toBe('3.000');
});

it('si escanea el siguiente sin elegir, queda la marcada y el siguiente también entra', function (): void {
    turnoAbierto();
    $producto = gpFrijol();
    gpArticulo('Aceite Clover 750 ml', '68.00', '7421000112233');

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', gpCodigoLibra())
        ->call('elegirPresentacion', 0, '7421000112233');

    expect(array_column($caja->get('lineas'), 'descripcion'))->toBe(['Frijol rojo Libra', 'Aceite Clover 750 ml'])
        ->and($caja->get('lineas')[0]['variante_id'])->toBe(gpPresentacion($producto, 'Libra')->id);
});

it('con el selector abierto F2 no cobra: falta decidir qué se lleva', function (): void {
    turnoAbierto();
    gpFrijol();
    gpArticulo('Aceite Clover 750 ml', '68.00', '7421000112233');

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '7421000112233')
        ->call('buscar', gpCodigoLibra())
        ->call('abrirCobro')
        ->assertSet('cobrando', false);
});

it('el fardo con su propio código entra directo, y el código de la unidad no pregunta', function (): void {
    turnoAbierto();
    $unidad = gpArticulo('Gaseosa cola 600 ml', '25.00', '0200000000011');
    $fardo = Variante::create([
        'producto_id'         => $unidad->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'fardo',
        'nombre_variante'     => 'Fardo',
        'precio_venta'        => '270.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
        'variante_base_id'    => $unidad->id,
        'factor_base'         => '12',
    ]);
    CodigoBarra::create(['variante_id' => $fardo->id, 'codigo' => '0200000000028', 'es_principal' => true]);

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '0200000000011')
        ->assertSet('presentaciones', null)
        ->call('buscar', '0200000000028')
        ->assertSet('presentaciones', null);

    expect(array_column($caja->get('lineas'), 'variante_id'))->toBe([$unidad->id, $fardo->id]);
});

// ── La entrada de mercadería ─────────────────────────────────────────────

it('en la entrada el código compartido pregunta cuál presentación entró', function (): void {
    gpFrijol();

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', gpCodigoLibra())
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'varios'
            && count($r['opciones']) === 3
            && in_array('Frijol rojo · Quintal de 100 libras', array_column($r['opciones'], 'etiqueta'), true));
});
