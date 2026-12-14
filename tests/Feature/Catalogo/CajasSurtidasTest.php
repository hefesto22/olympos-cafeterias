<?php

declare(strict_types=1);

use App\Domain\Exceptions\CatalogoException;
use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\CostoDeEntrada;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\ModoVenta;
use App\Enums\TipoMovimiento;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Models\VentaLineaComponente;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use App\Services\Catalogo\SurtidoService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Services\Venta\DevolverVentaService;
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
| CAJAS SURTIDAS Y CAJAS DE UN SABOR (6-dic-2026)
|--------------------------------------------------------------------------
| "Una caja trae un código de barras y esa caja trae 3 presentaciones, cada
| una con su código distinto: vainilla, chocolate y fresa; y a veces la caja
| trae de una sola presentación, una caja solo de vainilla."
|
| Decisiones: inventario POR SABOR · el reparto se corrige al recibir ·
| precio igual entre sabores, editable (Duplicar).
|
|   Malteada Vainilla / Chocolate / Fresa · L 25 c/u · costo L 5
|   Caja surtida: 8 de cada una · L 540 · costo 24 × L 5 = L 120
*/

function csCodigoCaja(): string
{
    return '7420000009991';
}

function csValor(string $valor): int
{
    $atributo = Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))
        ->where('nombre', 'Presentación')
        ->firstOrFail();

    return (int) AtributoValor::query()->where('atributo_id', $atributo->id)->where('valor', $valor)->value('id');
}

/**
 * Un sabor por unidad, con su código. `$codigoCaja` le agrega la caja de 24
 * de ese solo sabor con el código que trae por fuera; null = sin caja.
 */
function csSabor(string $sabor, string $codigo, ?string $codigoCaja = null, string $hay = '30'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'Malteada '.$sabor,
        'slug'             => 'malteada-'.Str::slug($sabor).'-'.Str::lower(Str::random(4)),
        'activo'           => true,
    ]);

    $unidad = (string) csValor('Unidad');
    $filas = [[
        'clave'        => $unidad, 'valores' => [csValor('Unidad')], 'codigo' => $codigo, 'base' => null,
        'precio_venta' => '25.00', 'costo' => '0', 'tasa_isv' => '0.1500', 'controla_existencia' => true, 'activo' => true,
    ]];

    if ($codigoCaja !== null) {
        $filas[] = [
            'clave'        => (string) csValor('Caja'), 'valores' => [csValor('Caja')], 'codigo' => $codigoCaja, 'base' => $unidad, 'factor_base' => '24',
            'precio_venta' => '540.00', 'costo' => '0', 'tasa_isv' => '0.1500', 'controla_existencia' => true, 'activo' => true,
        ];
    }

    app(GuardarMatrizVariantesService::class)->guardar($producto, $filas);

    $variante = csPresentacion($producto, 'Unidad');

    if ($hay !== '0') {
        app(RegistrarEntradaService::class)->registrar(
            tienda: laTienda(),
            usuario: elCajero(),
            fecha: Carbon::today(),
            lineas: [new LineaDeEntrada($variante->id, $hay, '5.00')],
        );
    }

    return $variante;
}

function csPresentacion(Producto $producto, string $valor): Variante
{
    return Variante::query()
        ->where('producto_id', $producto->id)
        ->where('clave_atributos', (string) csValor($valor))
        ->firstOrFail();
}

/**
 * La caja surtida, con su código y lo que trae.
 *
 * @param array<int, array{0: Variante, 1: string}> $trae
 */
function csSurtida(array $trae, string $codigo = '7420000009991', string $precio = '540.00'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'surtido')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'Malteadas caja surtida',
        'slug'             => 'malteadas-surtida-'.Str::lower(Str::random(4)),
        'activo'           => true,
    ]);

    $caja = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => '120.0000',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $caja->id, 'codigo' => $codigo, 'es_principal' => true]);

    app(SurtidoService::class)->guardar($caja, array_map(
        static fn (array $t): array => ['componente_id' => $t[0]->id, 'cantidad' => $t[1]],
        $trae,
    ));

    return $caja;
}

/**
 * @return array{0: Variante, 1: Variante, 2: Variante, 3: Variante} vainilla, chocolate, fresa y la caja
 */
function csLasTres(string $hayFresa = '30'): array
{
    $vainilla = csSabor('Vainilla', '7420000000011');
    $chocolate = csSabor('Chocolate', '7420000000028');
    $fresa = csSabor('Fresa', '7420000000035', hay: $hayFresa);

    return [$vainilla, $chocolate, $fresa, csSurtida([[$vainilla, '8'], [$chocolate, '8'], [$fresa, '8']])];
}

function csVender(CajaSesion $turno, Variante $variante, string $cantidad): Venta
{
    return cobrador()->cobrar(
        sesion: $turno,
        cajero: elCajero(),
        lineas: [new LineaDeVenta($variante->id, 'Malteadas caja surtida', $cantidad, (string) $variante->precio_venta, '0.1500', (string) $variante->costo)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, Dinero::redondear(Dinero::multiplicar($variante->precio_venta, $cantidad)))],
        idempotencyKey: Str::uuid()->toString(),
    );
}

function csHay(Variante $variante): string
{
    return (string) Existencia::query()
        ->where('tienda_id', laTienda()->id)
        ->where('variante_id', $variante->varianteDeExistencia()->id)
        ->value('cantidad');
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);

    config(['pos.negocio' => 'abarroteria']);
    // Estos números son del kardex con el costo tal como se escribe. El costo
    // con ISV (10-dic-2026) tiene su archivo: DescuentoFleteYTotalTest.
    config(['pos.negocios.abarroteria.costo_con_isv' => false]);
    laTienda()->update(['modo_venta' => ModoVenta::Escaner]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

// ── La caja surtida ──────────────────────────────────────────────────────

it('la caja surtida se carga desde el formulario: código, precio y lo que trae', function (): void {
    $vainilla = csSabor('Vainilla', '7420000000011');
    $chocolate = csSabor('Chocolate', '7420000000028');
    $fresa = csSabor('Fresa', '7420000000035');

    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'Malteadas caja surtida',
            'tipo_producto_id' => TipoProducto::where('slug', 'surtido')->firstOrFail()->id,
            'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
        ])
        ->assertSet('data.es_surtido', true)
        ->assertSee('Para combos y canastas')
        ->assertSee('Código de la caja')
        ->assertFormFieldHidden('controla_existencia_general');

    $pantalla->set('data.componentes', [
        'a' => ['componente_id' => $vainilla->id, 'cantidad' => '8'],
        'b' => ['componente_id' => $chocolate->id, 'cantidad' => '8'],
        'c' => ['componente_id' => $fresa->id, 'cantidad' => '8'],
    ]);

    $clave = array_key_first($pantalla->get('data.matriz'));

    // El costo de la caja es lo que trae: 24 × L 5.00, sin escribirlo.
    expect(Dinero::redondear($pantalla->get("data.matriz.{$clave}.costo")))->toBe('120.00');

    $pantalla->assertSee('Trae <strong class="tabular-nums">24</strong> en total', false)
        ->set("data.matriz.{$clave}.precio_venta", '540.00')
        ->set('data.codigo_producto', csCodigoCaja())
        ->call('create')
        ->assertHasNoFormErrors();

    $caja = Variante::query()->whereHas('codigoPrincipal', fn ($q) => $q->where('codigo', csCodigoCaja()))->firstOrFail();

    expect($caja->controla_existencia)->toBeFalse()
        ->and($caja->costo)->toBe('120.0000')
        ->and($caja->precio_venta)->toBe('540.00')
        ->and($caja->componentes()->pluck('cantidad', 'componente_id')->all())
        ->toEqual([$vainilla->id => '8.000', $chocolate->id => '8.000', $fresa->id => '8.000'])
        // No tiene estante propio: no sale en Existencias.
        ->and(Existencia::query()->where('variante_id', $caja->id)->exists())->toBeFalse();

    // Al editarla vuelve con lo que trae.
    Livewire::test(EditProducto::class, ['record' => $caja->producto->getRouteKey()])
        ->assertSet('data.es_surtido', true)
        ->assertSet('data.codigo_producto', csCodigoCaja())
        ->assertSee('Malteada Fresa');
});

it('una caja surtida sin lo que trae no se guarda', function (): void {
    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'Caja vacía',
            'tipo_producto_id' => TipoProducto::where('slug', 'surtido')->firstOrFail()->id,
            'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
        ]);

    $clave = array_key_first($pantalla->get('data.matriz'));

    $pantalla->set("data.matriz.{$clave}.precio_venta", '540.00')
        ->call('create')
        ->assertHasFormErrors(['componentes']);

    expect(Producto::query()->where('nombre', 'Caja vacía')->exists())->toBeFalse();
});

it('no deja meter una caja surtida adentro de otra, ni algo sin inventario', function (): void {
    [$vainilla, , $fresa, $caja] = csLasTres();
    $otra = csSurtida([[$vainilla, '6']], '7420000009984');
    $sinInventario = csSabor('Coco', '7420000000042', hay: '0');
    $sinInventario->update(['controla_existencia' => false]);

    expect(fn () => app(SurtidoService::class)->guardar($otra, [['componente_id' => $caja->id, 'cantidad' => '1']]))
        ->toThrow(CatalogoException::class, 'también es una caja surtida')
        ->and(fn () => app(SurtidoService::class)->guardar($otra, [['componente_id' => $sinInventario->id, 'cantidad' => '1']]))
        ->toThrow(CatalogoException::class, 'no lleva inventario')
        ->and(fn () => app(SurtidoService::class)->guardar($otra, [['componente_id' => $vainilla->id, 'cantidad' => '0']]))
        ->toThrow(CatalogoException::class, 'más de cero')
        // El buscador de «Qué trae» no ofrece cajas ni lo que no lleva
        // inventario, y encuentra por el código escaneado.
        ->and(app(SurtidoService::class)->opciones('malteada'))->toHaveCount(3)
        ->and(app(SurtidoService::class)->opciones('7420000000035'))->toBe([$fresa->id => 'Malteada Fresa · Unidad']);
});

it('vender dos cajas saca 16 de cada sabor y congela lo que salió', function (): void {
    [$vainilla, $chocolate, $fresa, $caja] = csLasTres();

    $venta = csVender(turnoAbierto(), $caja, '2');
    $linea = $venta->lineas()->firstOrFail();

    expect(csHay($vainilla))->toBe('14.000')
        ->and(csHay($chocolate))->toBe('14.000')
        ->and(csHay($fresa))->toBe('14.000')
        // El costo de la caja es lo que salió: 24 × L 5.00.
        ->and($linea->costo_unitario)->toBe('120.0000')
        ->and($linea->componentes()->orderBy('id')->get(['variante_id', 'cantidad', 'costo_unitario'])->toArray())->toBe([
            ['variante_id' => $vainilla->id, 'cantidad' => '16.000', 'costo_unitario' => '5.0000'],
            ['variante_id' => $chocolate->id, 'cantidad' => '16.000', 'costo_unitario' => '5.0000'],
            ['variante_id' => $fresa->id, 'cantidad' => '16.000', 'costo_unitario' => '5.0000'],
        ])
        ->and(MovimientoInventario::query()->where('referencia_id', $venta->id)->where('tipo', TipoMovimiento::Venta->value)->count())->toBe(3);
});

it('si falta un sabor la caja no se vende, y no deja rastro', function (): void {
    [$vainilla, , $fresa, $caja] = csLasTres(hayFresa: '5');
    $turno = turnoAbierto();

    expect(fn () => csVender($turno, $caja, '1'))->toThrow(InventarioException::class);

    expect(Venta::query()->count())->toBe(0)
        ->and(csHay($vainilla))->toBe('30.000')
        ->and(csHay($fresa))->toBe('5.000');
});

it('en la caja, escanear la surtida la agrega; si falta un sabor, dice cuál', function (): void {
    [, , , $caja] = csLasTres();
    turnoAbierto();

    $pantalla = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', csCodigoCaja())
        ->assertSet('presentaciones', null);

    expect(array_column($pantalla->get('lineas'), 'variante_id'))->toBe([$caja->id])
        ->and($pantalla->get('lineas')[0]['precio'])->toBe('540.00');

    // Tres cajas piden 24 de fresa y hay 30; la cuarta ya no alcanza.
    $pantalla->call('buscar', '2*'.csCodigoCaja());
    expect($pantalla->get('lineas')[0]['cantidad'])->toBe('3.000');

    $pantalla->call('buscar', csCodigoCaja())->assertNotified();
    expect($pantalla->get('lineas')[0]['cantidad'])->toBe('3.000');
});

it('devolver una de dos cajas vuelve 8 de cada sabor al costo con que salió', function (): void {
    [$vainilla, $chocolate, $fresa, $caja] = csLasTres();
    $venta = csVender(turnoAbierto(), $caja, '2');

    // Después entra mercadería más cara: la devolución NO usa ese costo.
    app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: [new LineaDeEntrada($vainilla->id, '10', '9.00')],
    );

    // Y la caja cambia de reparto: la devolución devuelve lo que salió.
    app(SurtidoService::class)->guardar($caja, [['componente_id' => $vainilla->id, 'cantidad' => '24']]);

    $devolucion = app(DevolverVentaService::class)->devolver(
        $venta,
        elCajero(),
        [$venta->lineas()->firstOrFail()->id => ['cantidad' => '1', 'al_estante' => true]],
        'Venía golpeada',
        Str::uuid()->toString(),
    );

    expect(csHay($vainilla))->toBe('32.000')
        ->and(csHay($chocolate))->toBe('22.000')
        ->and(csHay($fresa))->toBe('22.000')
        ->and($devolucion->costo_repuesto)->toBe('120.00')
        ->and(MovimientoInventario::query()
            ->where('tipo', TipoMovimiento::Devolucion->value)
            ->pluck('valor')
            ->all())->toBe(['40.00', '40.00', '40.00']);
});

it('anular la venta de la caja devuelve todos los sabores', function (): void {
    [$vainilla, $chocolate, $fresa, $caja] = csLasTres();
    $venta = csVender(turnoAbierto(), $caja, '2');

    cobrador()->anular($venta, elCajero(), 'Se equivocó de caja');

    expect(csHay($vainilla))->toBe('30.000')
        ->and(csHay($chocolate))->toBe('30.000')
        ->and(csHay($fresa))->toBe('30.000')
        // Lo congelado no se borra: la venta anulada sigue diciendo qué salió.
        ->and(VentaLineaComponente::query()->count())->toBe(3);
});

it('al recibir, la caja surtida pregunta su costo y se abre en sus sabores para corregir el reparto', function (): void {
    [$vainilla, $chocolate, $fresa, $caja] = csLasTres();

    // 11-dic-2026: el combo pregunta cuánto costó antes de abrirse.
    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', '2*'.csCodigoCaja())
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'combo' && $r['combo']['combos'] === 2);

    // Sin costo, cada sabor entra con su último costo, como antes.
    $pantalla->call('recibirCombo', $caja->id, 2, '')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado'
            && str_contains($r['mensaje'], '16 Malteada Fresa · Unidad')
            && str_contains($r['mensaje'], 'último costo'));

    /** @var array<string, array<string, mixed>> $estado */
    $estado = $pantalla->get('data.lineas');
    $lineas = collect($estado)->keyBy('variante_id');

    expect($lineas->keys()->all())->toBe([$vainilla->id, $chocolate->id, $fresa->id])
        ->and($lineas->pluck('cantidad')->all())->toBe(['16', '16', '16'])
        // Cada sabor con su último costo, para corregir si cambió.
        ->and($lineas[$vainilla->id]['costo_unitario'])->toBe('5.00');

    // Otra caja suma en las mismas líneas.
    $pantalla->call('recibirCombo', $caja->id, 1, '');

    /** @var array<string, array<string, mixed>> $despues */
    $despues = $pantalla->get('data.lineas');

    expect(array_column($despues, 'cantidad'))->toBe(['24', '24', '24']);
});

it('la caja surtida no sale en la línea a mano de la entrada: no tiene existencia propia', function (): void {
    csLasTres();

    expect(implode('|', EntradaForm::buscar('malteada', conSurtidas: false)))->not->toContain('surtida')
        ->and(implode('|', EntradaForm::buscar('surtida')))->toContain('caja surtida: se abre en lo que trae');
});

// ── La caja de un solo sabor ─────────────────────────────────────────────

it('la caja de un solo sabor con su código entra directo en caja, y la unidad ya no pregunta', function (): void {
    $vainilla = csSabor('Vainilla', '7420000000011', codigoCaja: '17420000000018', hay: '48');
    $cajaVainilla = csPresentacion($vainilla->producto, 'Caja');
    $turno = turnoAbierto();

    $pantalla = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', '17420000000018')
        ->assertSet('presentaciones', null)
        ->call('buscar', '7420000000011')
        ->assertSet('presentaciones', null);

    expect(array_column($pantalla->get('lineas'), 'variante_id'))->toBe([$cajaVainilla->id, $vainilla->id])
        ->and($pantalla->get('lineas')[0]['precio'])->toBe('540.00');

    // Vender la caja descuenta 24 unidades de vainilla.
    csVender($turno, $cajaVainilla, '1');

    expect(csHay($vainilla))->toBe('24.000');
});

it('en la entrada, el código de la caja de un sabor entra como caja', function (): void {
    $vainilla = csSabor('Vainilla', '7420000000011', codigoCaja: '17420000000018', hay: '0');
    $cajaVainilla = csPresentacion($vainilla->producto, 'Caja');

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', '17420000000018')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    expect(array_column($pantalla->get('data.lineas'), 'variante_id'))->toBe([$cajaVainilla->id]);
});

it('el formulario guarda el código propio de la caja de un sabor, y rechaza uno ajeno', function (): void {
    $vainilla = csSabor('Vainilla', '7420000000011', codigoCaja: '', hay: '0');
    $producto = $vainilla->producto;
    csSabor('Fresa', '7420000000035', hay: '0');

    $pantalla = Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertSee('Código de barras');

    /** @var array<string, array<string, mixed>> $matriz */
    $matriz = $pantalla->get('data.matriz');
    $fila = collect($matriz)->search(fn (array $f): bool => $f['nombre'] === 'Caja');

    $pantalla->set("data.matriz.{$fila}.codigo", '7420000000035')
        ->call('save')
        ->assertHasFormErrors(["matriz.{$fila}.codigo"]);

    $pantalla->set("data.matriz.{$fila}.codigo", '17420000000018')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(csPresentacion($producto, 'Caja')->codigoPrincipal()->value('codigo'))->toBe('17420000000018')
        ->and(csPresentacion($producto, 'Unidad')->codigoPrincipal()->value('codigo'))->toBe('7420000000011')
        ->and(csPresentacion($producto, 'Unidad')->empaquesSinCodigoPropio())->toHaveCount(0);
});

// ── Duplicar: los sabores hermanos ───────────────────────────────────────

it('duplicar crea el otro sabor igual, con su nombre y sus códigos', function (): void {
    $vainilla = csSabor('Vainilla', '7420000000011', codigoCaja: '17420000000018');
    $caja = csPresentacion($vainilla->producto, 'Caja');

    Livewire::test(ListProductos::class)
        ->callTableAction('duplicar', $vainilla->producto, data: [
            'nombre'  => 'Malteada Fresa',
            'codigos' => [$vainilla->id => '7420000000035', $caja->id => '17420000000025'],
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Listo: «Malteada Fresa»');

    $fresa = Producto::query()->where('nombre', 'Malteada Fresa')->firstOrFail();
    $unidad = csPresentacion($fresa, 'Unidad');
    $cajaFresa = csPresentacion($fresa, 'Caja');

    expect($fresa->categoria_id)->toBe($vainilla->producto->categoria_id)
        ->and($unidad->precio_venta)->toBe('25.00')
        ->and($cajaFresa->precio_venta)->toBe('540.00')
        ->and($cajaFresa->variante_base_id)->toBe($unidad->id)
        ->and($cajaFresa->factor_base)->toBe('24.000')
        ->and($unidad->codigoPrincipal()->value('codigo'))->toBe('7420000000035')
        ->and($cajaFresa->codigoPrincipal()->value('codigo'))->toBe('17420000000025')
        // El costo de hoy como inicial; la existencia nace en cero.
        ->and($unidad->costo)->toBe('5.0000')
        ->and(csHay($unidad))->toBe('0.000');
});

it('no duplica con un nombre que ya existe ni con un código ajeno', function (): void {
    $vainilla = csSabor('Vainilla', '7420000000011');
    csSabor('Fresa', '7420000000035', hay: '0');

    Livewire::test(ListProductos::class)
        ->callTableAction('duplicar', $vainilla->producto, data: [
            'nombre'  => 'Malteada Chocolate',
            'codigos' => [$vainilla->id => '7420000000035'],
        ])
        ->assertHasTableActionErrors(["codigos.{$vainilla->id}"]);

    Livewire::test(ListProductos::class)
        ->callTableAction('duplicar', $vainilla->producto, data: [
            'nombre'  => 'malteada fresa',
            'codigos' => [$vainilla->id => ''],
        ])
        ->assertNotified('No se creó');

    expect(Producto::query()->count())->toBe(2);
});

// ── Los sabores DENTRO del producto (6-dic-2026) ─────────────────────────
//
// "Son 3 unidades de presentación ya que es vainilla, fresa, chocolate: debe
// poder crearse desde acá, al crear el producto y sus presentaciones." Como
// un súper grande: Malteada con sus sabores adentro, cada uno con su código y
// su existencia, su caja de un sabor, y la caja surtida que no tiene
// existencia propia.

function csAtributoSabor(): Atributo
{
    return Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))
        ->where('valores_libres', true)
        ->firstOrFail();
}

function csSaborId(string $sabor): int
{
    return (int) AtributoValor::query()->where('atributo_id', csAtributoSabor()->id)->where('valor', $sabor)->value('id');
}

function csPresentacionId(): int
{
    return (int) Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))
        ->where('nombre', 'Presentación')
        ->value('id');
}

/**
 * @param Testable<CreateProducto>|Testable<EditProducto> $pantalla
 */
function csFila(Testable $pantalla, string $nombre): string
{
    foreach ((array) $pantalla->get('data.matriz') as $clave => $fila) {
        if (is_array($fila) && ($fila['nombre'] ?? null) === $nombre) {
            return (string) $clave;
        }
    }

    throw new RuntimeException("No hay fila «{$nombre}» en la matriz.");
}

function csVariante(Producto $producto, string $nombre): Variante
{
    return Variante::query()->where('producto_id', $producto->id)->where('nombre_variante', $nombre)->firstOrFail();
}

/**
 * La Malteada con Vainilla, Chocolate y Fresa, por unidad y en caja de 24,
 * desde el formulario. Devuelve la pantalla lista para guardar.
 *
 * @return Testable<CreateProducto>
 */
function csMalteadaEnElFormulario(): Testable
{
    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'Malteada Lala 250 ml',
            'tipo_producto_id' => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
            'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
        ])
        ->set('data.libres.'.csAtributoSabor()->id, ['Vainilla', 'Chocolate', 'Fresa'])
        ->set('data.valores.'.csPresentacionId(), [csValor('Unidad'), csValor('Caja')]);

    // Lo que se escribe en Vainilla lo toman los otros sabores.
    $pantalla->set('data.matriz.'.csFila($pantalla, 'Vainilla · Unidad').'.precio_venta', '25.00')
        ->set('data.matriz.'.csFila($pantalla, 'Vainilla · Caja').'.factor_base', '24')
        ->set('data.matriz.'.csFila($pantalla, 'Vainilla · Caja').'.precio_venta', '540.00')
        ->set('data.matriz.'.csFila($pantalla, 'Vainilla · Unidad').'.codigo', '7420000000011')
        ->set('data.matriz.'.csFila($pantalla, 'Chocolate · Unidad').'.codigo', '7420000000028')
        ->set('data.matriz.'.csFila($pantalla, 'Fresa · Unidad').'.codigo', '7420000000035')
        // La caja de solo vainilla trae su código por fuera.
        ->set('data.matriz.'.csFila($pantalla, 'Vainilla · Caja').'.codigo', '17420000000018');

    return $pantalla;
}

it('los sabores se cargan dentro del producto: sabor × presentación, cada caja de su sabor', function (): void {
    $pantalla = csMalteadaEnElFormulario();

    /** @var array<string, array<string, mixed>> $matriz */
    $matriz = $pantalla->get('data.matriz');

    expect(array_column($matriz, 'nombre'))->toBe([
        'Vainilla · Unidad', 'Vainilla · Caja',
        'Chocolate · Unidad', 'Chocolate · Caja',
        'Fresa · Unidad', 'Fresa · Caja',
    ])
        // Cada caja se engancha a la unidad de SU sabor.
        ->and($matriz[csFila($pantalla, 'Fresa · Caja')]['base'])->toBe($matriz[csFila($pantalla, 'Fresa · Unidad')]['clave'])
        // "Copian y se editan": el precio y cuántas trae, de Vainilla.
        ->and($matriz[csFila($pantalla, 'Chocolate · Unidad')]['precio_venta'])->toBe('25.00')
        ->and($matriz[csFila($pantalla, 'Fresa · Caja')]['precio_venta'])->toBe('540.00')
        ->and((string) $matriz[csFila($pantalla, 'Fresa · Caja')]['factor_base'])->toBe('24');

    // «Mismo precio para los 3 sabores» (encendido): el de Vainilla manda.
    $pantalla->set('data.matriz.'.csFila($pantalla, 'Vainilla · Unidad').'.precio_venta', '26.00');

    expect($pantalla->get('data.matriz.'.csFila($pantalla, 'Fresa · Unidad').'.precio_venta'))->toBe('26.00');

    // Apagado, cada sabor lleva el suyo: cambiar uno no mueve a los otros.
    $pantalla->set('data.mismo_precio', false)
        ->set('data.matriz.'.csFila($pantalla, 'Fresa · Unidad').'.precio_venta', '27.00')
        ->set('data.matriz.'.csFila($pantalla, 'Vainilla · Unidad').'.precio_venta', '25.50');

    expect($pantalla->get('data.matriz.'.csFila($pantalla, 'Chocolate · Unidad').'.precio_venta'))->toBe('26.00')
        ->and($pantalla->get('data.matriz.'.csFila($pantalla, 'Fresa · Unidad').'.precio_venta'))->toBe('27.00');

    // Con sabores, cada uno trae su código en su fila: el de arriba no se pide.
    $pantalla->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->where('nombre', 'Malteada Lala 250 ml')->firstOrFail();
    $vainilla = csVariante($producto, 'Vainilla · Unidad');
    $cajaVainilla = csVariante($producto, 'Vainilla · Caja');

    expect($cajaVainilla->variante_base_id)->toBe($vainilla->id)
        ->and($cajaVainilla->factor_base)->toBe('24.000')
        ->and(csVariante($producto, 'Fresa · Caja')->variante_base_id)->toBe(csVariante($producto, 'Fresa · Unidad')->id)
        ->and($vainilla->codigoPrincipal()->value('codigo'))->toBe('7420000000011')
        ->and(csVariante($producto, 'Fresa · Unidad')->codigoPrincipal()->value('codigo'))->toBe('7420000000035')
        ->and($cajaVainilla->codigoPrincipal()->value('codigo'))->toBe('17420000000018')
        // La caja de Chocolate no trae código propio: comparte el del sabor.
        ->and(csVariante($producto, 'Chocolate · Caja')->codigoPrincipal()->exists())->toBeFalse()
        // Tres existencias, una por sabor: nada duplicado.
        ->and(Existencia::query()->whereIn('variante_id', $producto->variantes()->pluck('id'))->count())->toBe(3);
});

it('la caja surtida se arma en el mismo producto y al venderla sale de cada sabor', function (): void {
    $pantalla = csMalteadaEnElFormulario();

    $pantalla->set('data.surtida_activa', true)
        ->assertSee('Lo normal que trae de cada sabor')
        ->set('data.surtida_codigo', csCodigoCaja())
        ->set('data.surtida_precio', '540.00')
        ->set('data.surtida_trae', [csSaborId('Vainilla') => '8', csSaborId('Chocolate') => '8', csSaborId('Fresa') => '8'])
        ->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->where('nombre', 'Malteada Lala 250 ml')->firstOrFail();
    $caja = csVariante($producto, 'Caja surtida');

    expect($caja->controla_existencia)->toBeFalse()
        ->and($caja->precio_venta)->toBe('540.00')
        ->and($caja->codigoPrincipal()->value('codigo'))->toBe(csCodigoCaja())
        ->and($caja->componentes()->pluck('cantidad', 'componente_id')->all())->toEqual([
            csVariante($producto, 'Vainilla · Unidad')->id  => '8.000',
            csVariante($producto, 'Chocolate · Unidad')->id => '8.000',
            csVariante($producto, 'Fresa · Unidad')->id     => '8.000',
        ])
        ->and(Existencia::query()->where('variante_id', $caja->id)->exists())->toBeFalse();

    // Entra mercadería de cada sabor y se vende una caja surtida.
    foreach (['Vainilla', 'Chocolate', 'Fresa'] as $sabor) {
        app(RegistrarEntradaService::class)->registrar(
            tienda: laTienda(),
            usuario: elCajero(),
            fecha: Carbon::today(),
            lineas: [new LineaDeEntrada(csVariante($producto, "{$sabor} · Unidad")->id, '30', '5.00')],
        );
    }

    csVender(turnoAbierto(), $caja->refresh(), '1');

    expect(csHay(csVariante($producto, 'Vainilla · Unidad')))->toBe('22.000')
        ->and(csHay(csVariante($producto, 'Fresa · Unidad')))->toBe('22.000');

    // Al editarlo vuelve todo: los sabores, la caja surtida y lo que trae.
    Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertSet('data.libres.'.csAtributoSabor()->id, ['Vainilla', 'Chocolate', 'Fresa'])
        ->assertSet('data.surtida_activa', true)
        ->assertSet('data.surtida_codigo', csCodigoCaja())
        ->assertSet('data.surtida_trae.'.csSaborId('Fresa'), '8')
        ->call('save')
        ->assertHasNoFormErrors();

    expect($caja->refresh()->activo)->toBeTrue()
        ->and(Variante::query()->where('producto_id', $producto->id)->where('activo', true)->count())->toBe(7);
});

it('al encender la caja surtida trae lo de la caja, repartido parejo, y su precio', function (): void {
    $pantalla = csMalteadaEnElFormulario()->set('data.surtida_activa', true);

    expect((string) $pantalla->get('data.surtida_total'))->toBe('24')
        ->and($pantalla->get('data.surtida_precio'))->toBe('540.00')
        ->and($pantalla->get('data.surtida_trae'))->toBe([
            csSaborId('Vainilla')  => '8',
            csSaborId('Chocolate') => '8',
            csSaborId('Fresa')     => '8',
        ]);

    // 25 con tres sabores: lo que sobra va a los primeros.
    $pantalla->set('data.surtida_total', '25');

    expect(array_values((array) $pantalla->get('data.surtida_trae')))->toBe(['9', '8', '8']);

    // Cambiar un sabor a mano cambia el total.
    $pantalla->set('data.surtida_trae.'.csSaborId('Fresa'), '0');

    expect((string) $pantalla->get('data.surtida_total'))->toBe('17');
});

it('la caja surtida encendida sin decir qué trae no se guarda', function (): void {
    csMalteadaEnElFormulario()
        ->set('data.surtida_activa', true)
        ->set('data.surtida_trae', [])
        ->set('data.surtida_total', null)
        ->set('data.surtida_precio', '540.00')
        ->call('create')
        ->assertHasFormErrors(['surtida_activa']);

    expect(Producto::query()->where('nombre', 'Malteada Lala 250 ml')->exists())->toBeFalse();
});

it('a un producto con mercadería se le agregan sabores y lo que había queda en el primero', function (): void {
    // La malteada creada ayer sin sabores, con 30 en el estante y su caja.
    $vieja = csSabor('Vainilla', '7420000000011', codigoCaja: '17420000000018');
    $producto = $vieja->producto;
    $cajaVieja = csPresentacion($producto, 'Caja');

    $pantalla = Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->set('data.libres.'.csAtributoSabor()->id, ['Vainilla', 'Fresa']);

    expect(array_column((array) $pantalla->get('data.matriz'), 'nombre'))->toBe(['Vainilla · Unidad', 'Vainilla · Caja', 'Fresa · Unidad', 'Fresa · Caja'])
        ->and($pantalla->get('data.matriz.'.csFila($pantalla, 'Vainilla · Unidad').'.variante_id'))->toBe($vieja->id);

    $pantalla->set('data.matriz.'.csFila($pantalla, 'Fresa · Unidad').'.codigo', '7420000000035')
        ->call('save')
        ->assertHasNoFormErrors();

    // La MISMA variante, ahora «Vainilla · Unidad»: su existencia, sus códigos
    // y su caja siguen.
    expect($vieja->refresh()->nombre_variante)->toBe('Vainilla · Unidad')
        ->and($vieja->activo)->toBeTrue()
        ->and(csHay($vieja))->toBe('30.000')
        ->and($vieja->codigoPrincipal()->value('codigo'))->toBe('7420000000011')
        ->and($cajaVieja->refresh()->nombre_variante)->toBe('Vainilla · Caja')
        ->and($cajaVieja->variante_base_id)->toBe($vieja->id)
        ->and(csHay(csVariante($producto, 'Fresa · Unidad')))->toBe('0.000')
        ->and(csVariante($producto, 'Fresa · Caja')->variante_base_id)->toBe(csVariante($producto, 'Fresa · Unidad')->id);
});

it('el producto nuevo nace como abarrote, con el campo de sabores listo para escribir', function (): void {
    // 6-dic-2026: en el navegador el campo de sabores no guardaba nada
    // ("Livewire property data.libres.N cannot be found"): faltaba la llave.
    $pantalla = Livewire::test(CreateProducto::class);

    expect((int) $pantalla->get('data.tipo_producto_id'))->toBe(TipoProducto::where('slug', 'abarrote')->value('id'))
        ->and($pantalla->get('data.libres'))->toBe([csAtributoSabor()->id => []])
        ->and($pantalla->get('data.valores.'.csPresentacionId()))->toBe([csValor('Unidad')]);

    // 14-dic-2026: sin selector de tipo ni «Se vende por». Los sabores son
    // un interruptor; la unidad nace marcada para vender; «se compra», apagado.
    $pantalla->assertSee('Viene en sabores')
        ->assertSet('data.con_sabores', 'uno')
        ->assertSet('data.sabores_on', false)
        ->assertSet('data.marcas.'.csValor('Unidad'), ['vende' => true, 'compra' => false])
        ->assertDontSee('Abarrote por presentación')
        ->assertDontSee('Un solo sabor')
        ->assertFormFieldHidden('tipo_producto_id')
        ->assertFormFieldHidden('unidad_id')
        ->assertSee('Se vende por libra')
        ->assertSee('Lo que no se marca no se crea.');

    // Prendido, aparece el campo de los sabores.
    $pantalla->set('data.sabores_on', true)
        ->assertSet('data.con_sabores', 'varios')
        ->assertSee('Escribí el sabor u olor y Enter');
});

it('antes de guardar dice cómo se va a vender y a recibir', function (): void {
    csMalteadaEnElFormulario()
        ->set('data.surtida_activa', true)
        ->set('data.surtida_codigo', csCodigoCaja())
        ->set('data.surtida_precio', '540.00')
        ->set('data.surtida_trae', [csSaborId('Vainilla') => '8', csSaborId('Chocolate') => '8', csSaborId('Fresa') => '8'])
        // 6-dic-2026: en tarjetas, una por sabor, con precio y código.
        ->assertSee('Así queda')
        ->assertSee('17420000000018')
        ->assertSee('sin código propio')
        ->assertSee('Caja surtida de 24')
        ->assertSee('Lo normal: 8 Vainilla · 8 Chocolate · 8 Fresa', false)
        ->assertSee('Cualquier caja —de un sabor o surtida— pregunta qué traía', false)
        ->assertSee('3 renglones, uno por sabor (Vainilla, Chocolate, Fresa), contados por unidad.', false);
});

// ── Al recibir: «¿Qué traía la caja?» (6-dic-2026) ───────────────────────
//
// "Llegó una caja de 24 de malteada Sula y esa caja traía 3 presentaciones:
// que pregunte cuáles… al comprar se marca si la caja venía surtida y de
// qué, si solo de vainilla y fresa o solo chocolate."

function csMalteadaGuardada(): Producto
{
    csMalteadaEnElFormulario()
        ->set('data.surtida_activa', true)
        ->set('data.surtida_codigo', csCodigoCaja())
        ->set('data.surtida_precio', '540.00')
        ->set('data.surtida_trae', [csSaborId('Vainilla') => '8', csSaborId('Chocolate') => '8', csSaborId('Fresa') => '8'])
        ->call('create')
        ->assertHasNoFormErrors();

    return Producto::query()->where('nombre', 'Malteada Lala 250 ml')->firstOrFail();
}

it('escanear la caja surtida pregunta qué traía, con su reparto ya puesto', function (): void {
    $producto = csMalteadaGuardada();

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', '2*'.csCodigoCaja())
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'caja'
            && $r['caja']['trae'] === 24
            && $r['caja']['cajas'] === 2
            && $r['caja']['titulo'] === 'Malteada Lala 250 ml · Caja surtida de 24'
            && array_column($r['caja']['sabores'], 'cantidad', 'nombre') === ['Vainilla' => 16, 'Chocolate' => 16, 'Fresa' => 16]
            && $r['caja']['sabores'][0]['id'] === csVariante($producto, 'Vainilla · Unidad')->id)
        // Todavía no agrega nada: espera la respuesta.
        ->assertSet('data.lineas', fn (mixed $lineas): bool => collect((array) $lineas)->filter(fn ($l) => filled($l['variante_id'] ?? null))->isEmpty());
});

it('la caja de un sabor también pregunta, con todo de ese sabor puesto', function (): void {
    $producto = csMalteadaGuardada();

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', '17420000000018')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'caja'
            && $r['caja']['titulo'] === 'Malteada Lala 250 ml · Caja de 24'
            && array_column($r['caja']['sabores'], 'cantidad', 'nombre') === ['Vainilla' => 24, 'Chocolate' => 0, 'Fresa' => 0]);

    expect($producto->exists)->toBeTrue();
});

it('lo que se marca entra por sabor: 2 cajas, solo vainilla y fresa', function (): void {
    $producto = csMalteadaGuardada();
    $vainilla = csVariante($producto, 'Vainilla · Unidad');
    $fresa = csVariante($producto, 'Fresa · Unidad');
    $caja = csVariante($producto, 'Caja surtida');

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('recibirCaja', $caja->id, '2', [$vainilla->id => 24, csVariante($producto, 'Chocolate · Unidad')->id => 0, $fresa->id => 24])
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado'
            && $r['mensaje'] === '✓ 2 cajas de Malteada Lala 250 ml: 24 Vainilla · 24 Fresa.');

    /** @var array<string, array<string, mixed>> $lineas */
    $lineas = $pantalla->get('data.lineas');

    expect(collect($lineas)->pluck('cantidad', 'variante_id')->all())->toBe([$vainilla->id => '24', $fresa->id => '24']);

    // Tiene que cuadrar con lo que traen las cajas.
    $pantalla->call('recibirCaja', $caja->id, '1', [$vainilla->id => 20])
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error'
            && $r['mensaje'] === 'Las cajas traen 24 y marcaste 20: revisá los sabores.');

    // Un sabor de otro producto no se cuela.
    $otro = csSabor('Coco', '7420000000042', hay: '0');
    $pantalla->call('recibirCaja', $caja->id, '1', [$otro->id => 24])
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error');
});

// ── El costo de la caja (11-dic-2026) ────────────────────────────────────
//
// "No deja colocar costo de la caja… costo con ISV": la factura dice lo que
// costó la caja, no cada malteada. Se escribe ese y se reparte parejo.

it('GOLDEN · el costo de la caja se reparte parejo entre los sabores y la entrada da lo de la factura', function (): void {
    $producto = csMalteadaGuardada();
    $vainilla = csVariante($producto, 'Vainilla · Unidad');
    $chocolate = csVariante($producto, 'Chocolate · Unidad');
    $fresa = csVariante($producto, 'Fresa · Unidad');
    $caja = csVariante($producto, 'Caja surtida');

    // 260 ÷ 24 = 10.8333…: cada sabor a 2 decimales (86.67) y el centavo de
    // más se le quita al primero, para que las tres líneas den L 260.00.
    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('recibirCaja', $caja->id, '1', [$vainilla->id => 8, $chocolate->id => 8, $fresa->id => 8], '260')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado'
            && $r['mensaje'] === '✓ 1 caja de Malteada Lala 250 ml: 8 Vainilla · 8 Chocolate · 8 Fresa. A L 260.00 la caja: L 10.83 c/u.');

    /** @var array<string, array{variante_id: int, cantidad: string, costo_unitario: string}> $lineas */
    $lineas = $pantalla->get('data.lineas');
    $importes = collect($lineas)->map(fn (array $l): string => CostoDeEntrada::importe($l['cantidad'], $l['costo_unitario'], '0'))->values()->all();

    expect(collect($lineas)->pluck('costo_unitario', 'variante_id')->all())
        ->toBe([$vainilla->id => '10.8325', $chocolate->id => '10.8338', $fresa->id => '10.8338'])
        ->and($importes)->toBe(['86.66', '86.67', '86.67'])
        ->and(Dinero::redondear(Dinero::sumar('0', ...$importes)))->toBe('260.00');
});

it('dos cajas de dos sabores a L 258 cada una: L 10.75 cada malteada, y el costo malo no agrega nada', function (): void {
    $producto = csMalteadaGuardada();
    $vainilla = csVariante($producto, 'Vainilla · Unidad');
    $fresa = csVariante($producto, 'Fresa · Unidad');
    $caja = csVariante($producto, 'Caja surtida');

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('recibirCaja', $caja->id, '1', [$vainilla->id => 24], '-5')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error'
            && $r['mensaje'] === 'El costo de la caja va en lempiras, sin signo menos. Ejemplo: 258.00')
        ->assertSet('data.lineas', fn (mixed $lineas): bool => collect((array) $lineas)->filter(fn ($l) => filled($l['variante_id'] ?? null))->isEmpty());

    $pantalla->call('recibirCaja', $caja->id, '2', [$vainilla->id => 24, $fresa->id => 24], '258.00')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado'
            && str_ends_with($r['mensaje'], 'A L 258.00 la caja: L 10.75 c/u.'));

    /** @var array<string, array<string, mixed>> $lineas */
    $lineas = $pantalla->get('data.lineas');

    expect(collect($lineas)->pluck('costo_unitario', 'variante_id')->all())->toBe([$vainilla->id => '10.75', $fresa->id => '10.75']);
});

it('la caja abre con lo que cuesta hoy, como se escribe en la factura: con ISV o exento', function (): void {
    $producto = csMalteadaGuardada();
    $caja = csVariante($producto, 'Caja surtida');

    // En el súper el costo se escribe con ISV (10-dic-2026). L 10 sin ISV
    // al 15 % son L 11.50 en la factura: la caja de 24, L 276.00.
    config(['pos.negocios.abarroteria.costo_con_isv' => true]);
    Variante::query()->where('producto_id', $producto->id)->update(['tasa_isv' => '0.1500']);
    Variante::query()->whereIn('id', [
        csVariante($producto, 'Vainilla · Unidad')->id,
        csVariante($producto, 'Chocolate · Unidad')->id,
        csVariante($producto, 'Fresa · Unidad')->id,
    ])->update(['costo' => '10.0000']);

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', csCodigoCaja())
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'caja'
            && $r['caja']['costo'] === '276.00'
            && $r['caja']['isv'] === 'con ISV');

    // La de 276 con ISV entra a L 11.50 cada una, como en la factura.
    $lineas = Livewire::test(CreateEntrada::class)
        ->call('recibirCaja', $caja->id, '1', [
            csVariante($producto, 'Vainilla · Unidad')->id => 24,
        ], '276')
        ->get('data.lineas');

    expect(collect((array) $lineas)->pluck('costo_unitario')->filter()->values()->all())->toBe(['11.50']);

    // Exento: "solo costo si es exento".
    Variante::query()->whereKey($caja->id)->update(['tasa_isv' => '0.0000']);

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', csCodigoCaja())
        ->assertReturned(fn (array $r): bool => $r['caja']['isv'] === 'exento: solo el costo');
});

// ── Los cuatro pasos y «otro tamaño» (6-dic-2026, diseño aprobado) ───────
//
// "¿Acá cómo creamos ese producto y sus presentaciones?": la pajilla se carga
// en cuatro pasos —el producto, los sabores, cómo se vende, los códigos— y de
// ahí sale la de medio litro con «Guardar y hacer otro tamaño».

it('el paso 3 es una fila por presentación y el 4 un código por sabor, que salta solo', function (): void {
    $pantalla = csMalteadaEnElFormulario();

    $pantalla->assertSee('Presentaciones, códigos y precios')
        ->assertSee('Mismo precio para los 3 sabores')
        ->assertSee('Códigos de barras de cada sabor')
        ->assertSee('Caja de 24')
        // Cada casilla del lector salta a la siguiente con el Enter.
        ->assertSee('data-codigos="si"', false)
        ->assertSee('data-codigo="si"', false);

    // Con «mismo precio» apagado, el precio de cada sabor va en el paso 4.
    $pantalla->set('data.mismo_precio', false)
        ->assertSee('por sabor, abajo');
});

it('guardar y hacer otro tamaño abre «Duplicar» del recién creado', function (): void {
    csMalteadaEnElFormulario()
        ->call('crearOtroTamano')
        ->assertHasNoFormErrors()
        ->assertRedirectContains('otro_tamano=1');

    $producto = Producto::query()->where('nombre', 'Malteada Lala 250 ml')->firstOrFail();

    // Abre en la misma carga, con lo de la pajilla puesto.
    Livewire::withQueryParams(['otro_tamano' => 1]);

    Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertActionMounted('duplicar')
        ->assertSchemaStateSet(['nombre' => 'Malteada Lala 250 ml', 'surtida_total' => null], 'mountedActionSchema0');
});

it('al editar abre con sus sabores, el mismo precio y lo que trae la caja surtida', function (): void {
    $producto = csMalteadaGuardada();

    $pantalla = Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertSet('data.con_sabores', 'varios')
        ->assertSet('data.mismo_precio', true)
        ->assertSet('data.surtida_total', '24')
        // Guardado con sabores, no se pasa a «Un solo sabor» de un clic.
        ->assertSee('Así queda');

    // Un sabor con otro precio: abre con «mismo precio» apagado.
    csVariante($producto, 'Fresa · Unidad')->update(['precio_venta' => '27.00']);

    Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertSet('data.mismo_precio', false);

    expect($pantalla->get('data.matriz'))->toHaveCount(6);
});

it('otro tamaño: la de medio litro con su caja de 12, sus precios y sus códigos', function (): void {
    $pajilla = csMalteadaGuardada();
    $unidad = csVariante($pajilla, 'Vainilla · Unidad');
    // El aviso de «creado» de la pajilla queda reclamado en la sesión y
    // taparía el del nuevo.
    session()->forget(['filament.notifications', 'filament.claimed_notifications']);

    Livewire::test(ListProductos::class)
        ->callTableAction('duplicar', $pajilla, data: [
            'nombre' => 'Malteada Lala medio litro',
            // 0 = la unidad, 1 = la caja: el orden del formulario.
            'pres' => [
                0 => ['costo' => '26', 'precio' => '32.00'],
                1 => ['factor' => '12', 'precio' => '372.00'],
            ],
            'codigos' => [
                $unidad->id                                    => '7420000000103',
                csVariante($pajilla, 'Chocolate · Unidad')->id => '7420000000110',
                csVariante($pajilla, 'Caja surtida')->id       => '7420000000998',
            ],
            'surtida_total' => '12',
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Listo: «Malteada Lala medio litro»');

    $medio = Producto::query()->where('nombre', 'Malteada Lala medio litro')->firstOrFail();
    $caja = csVariante($medio, 'Fresa · Caja');
    $surtida = csVariante($medio, 'Caja surtida');

    expect(csVariante($medio, 'Vainilla · Unidad')->precio_venta)->toBe('32.00')
        ->and(csVariante($medio, 'Fresa · Unidad')->precio_venta)->toBe('32.00')
        ->and(csVariante($medio, 'Fresa · Unidad')->costo)->toBe('26.0000')
        ->and($caja->factor_base)->toBe('12.000')
        ->and($caja->precio_venta)->toBe('372.00')
        ->and($caja->costo)->toBe('312.0000')
        ->and(csVariante($medio, 'Vainilla · Unidad')->codigoPrincipal()->value('codigo'))->toBe('7420000000103')
        ->and(csVariante($medio, 'Chocolate · Unidad')->codigoPrincipal()->value('codigo'))->toBe('7420000000110')
        // La surtida de 12, repartida parejo, al precio de la caja de 12.
        ->and($surtida->precio_venta)->toBe('372.00')
        ->and($surtida->codigoPrincipal()->value('codigo'))->toBe('7420000000998')
        ->and($surtida->componentes()->pluck('cantidad')->all())->toBe(['4.000', '4.000', '4.000'])
        // La pajilla no cambió.
        ->and($unidad->refresh()->precio_venta)->toBe('25.00')
        ->and(csVariante($pajilla, 'Vainilla · Caja')->factor_base)->toBe('24.000');
});

it('repartir la caja surtida: parejo, y lo que sobra a los primeros', function (): void {
    $servicio = app(SurtidoService::class);

    expect($servicio->repartir('24', [5, 6, 7]))->toBe([5 => '8', 6 => '8', 7 => '8'])
        ->and($servicio->repartir('25', [5, 6, 7]))->toBe([5 => '9', 6 => '8', 7 => '8'])
        ->and($servicio->repartir('2', [5, 6, 7]))->toBe([5 => '1', 6 => '1', 7 => '0'])
        ->and($servicio->repartir('0', [5, 6]))->toBe([])
        ->and($servicio->repartir('12', []))->toBe([]);
});
