<?php

declare(strict_types=1);

use App\Domain\Catalogo\ProductoNuevo;
use App\Domain\ValueObjects\CodigoBarras;
use App\Enums\ModoVenta;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Widgets\AvisosWidget;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Variante;
use App\Services\Catalogo\AltaDeProductoService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| PRESENTACIONES, NOMBRES Y AVISOS DE PRECIO (14-dic-2026)
|--------------------------------------------------------------------------
| "No hagas solo lo que yo te diga, pensá más allá". El fardo que se reconoce
| por su código de 14 dígitos, la ganancia propia del empaque, los nombres
| que no se repiten y lo que se vende con pérdida.
*/

const PA_UNIDAD = '7421000198772';
const PA_FARDO = '17421000198779';

function paCategoria(): int
{
    return (int) Categoria::where('slug', 'galletas')->firstOrFail()->id;
}

function paGalleta(?string $empaque = null, ?string $ganancia = '20', string $precio = '7.00'): Producto
{
    return app(AltaDeProductoService::class)->crear(new ProductoNuevo(
        nombre: 'Galleta María 200 g',
        categoriaId: paCategoria(),
        seVendePor: 'Unidad',
        tasaIsv: '0.1500',
        ganancia: $ganancia,
        precio: $precio,
        costo: '5.0000',
        codigo: PA_UNIDAD,
        empaque: $empaque,
        trae: $empaque !== null ? '24' : null,
        precioEmpaque: $empaque !== null ? '166.00' : null,
    ));
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    laTienda()->update(['mayusculas' => true]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('el código del fardo de la prueba lleva adentro el de la unidad', function (): void {
    expect(CodigoBarras::unidadDelEmpaque(PA_FARDO))->toBe(PA_UNIDAD);
});

// ── El fardo que se reconoce ─────────────────────────────────────────────

it('el fardo que ya tiene sin código: se reconoce, se le pone el código y entra', function (): void {
    $producto = paGalleta('Caja');
    $caja = Variante::query()->where('producto_id', $producto->id)->whereNotNull('variante_base_id')->firstOrFail();

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', PA_FARDO)
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'empaque'
            && $r['empaque']['producto'] === 'GALLETA MARÍA 200 G'
            && $r['empaque']['sin_codigo'][0]['id'] === $caja->id)
        ->call('asignarCodigo', $caja->id, PA_FARDO, '2')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    expect(CodigoBarra::where('codigo', PA_FARDO)->value('variante_id'))->toBe($caja->id)
        ->and(CodigoBarra::where('codigo', PA_FARDO)->value('es_principal'))->toBeTrue()
        ->and(array_values($pantalla->get('data.lineas'))[0]['cantidad'])->toBe('2');

    // La próxima vez ya no pregunta.
    $pantalla->call('agregarPorTexto', PA_FARDO)->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');
});

it('GOLDEN · el fardo que no tiene se crea con el código: 24 × L 5.00 al 20 % y 15 % = 165.60 → L 166.00', function (): void {
    $producto = paGalleta();
    $unidad = Variante::query()->where('producto_id', $producto->id)->firstOrFail();

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', '3*'.PA_FARDO)
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'empaque' && $r['empaque']['sin_codigo'] === [] && in_array('Fardo', $r['empaque']['empaques'], true))
        ->call('crearEmpaque', ['base_id' => $unidad->id, 'codigo' => PA_FARDO, 'cantidad' => '3', 'empaque' => 'Fardo', 'trae' => '24', 'ganancia' => '', 'precio' => ''])
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    $fardo = Variante::query()->where('producto_id', $producto->id)->whereNotNull('variante_base_id')->firstOrFail();
    $linea = array_values($pantalla->get('data.lineas'))[0];

    expect($fardo->variante_base_id)->toBe($unidad->id)
        ->and($fardo->factor_base)->toBe('24.000')
        ->and($fardo->precio_venta)->toBe('166.00')
        ->and(CodigoBarra::where('codigo', PA_FARDO)->value('variante_id'))->toBe($fardo->id)
        ->and($linea['variante_id'])->toBe($fardo->id)
        ->and($linea['cantidad'])->toBe('3')
        // 24 × 5.00 = 120.00 sin ISV → 138.00 como en la factura.
        ->and($linea['costo_unitario'])->toBe('138.00');
});

it('crear el fardo: lo que falta lo dice y no crea nada', function (array $cambios, string $mensaje): void {
    $producto = paGalleta('Fardo');
    $unidad = Variante::query()->where('producto_id', $producto->id)->whereNull('variante_base_id')->firstOrFail();

    Livewire::test(CreateEntrada::class)
        ->call('crearEmpaque', ['base_id' => $unidad->id, 'codigo' => PA_FARDO, 'cantidad' => '1', 'empaque' => 'Caja', 'trae' => '24', 'ganancia' => '', 'precio' => '', ...$cambios])
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], $mensaje));

    expect(CodigoBarra::where('codigo', PA_FARDO)->exists())->toBeFalse();
})->with([
    'trae uno'      => [['trae' => '1'], 'mayor que 1'],
    'de otra forma' => [['empaque' => 'Quintal'], 'Los empaques son'],
    'ya lo tiene'   => [['empaque' => 'Fardo'], 'ya tiene Fardo'],
]);

it('«no, es de otro producto» abre Producto nuevo, y en caja dice de qué es el empaque', function (): void {
    paGalleta();

    Livewire::test(CreateEntrada::class)
        ->call('productoNuevoCon', PA_FARDO, '1')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'nuevo' && $r['nuevo']['codigo'] === PA_FARDO);

    // En caja (modo escáner, como el súper): dice de qué producto es el empaque sin código.
    laTienda()->update(['modo_venta' => ModoVenta::Escaner]);
    turnoAbierto();

    Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', PA_FARDO)
        ->assertNotified('El código '.PA_FARDO.' es de un empaque de «GALLETA MARÍA 200 G» que todavía no tiene código. Vendé las unidades, o buscalo por nombre y elegí el empaque. Al recibirlo en una entrada, el código se le pone solo.');
});

// ── La ganancia del empaque y los avisos en Producto nuevo ───────────────

it('GOLDEN · el paquete de 3 con su ganancia: unidad L 35.00 al 15 %, paquete L 101.00 al 12 %', function (): void {
    Livewire::test(CreateEntrada::class)
        ->call('preciosDelNuevo', '90.00', '15', '0.1500', '3', true, '12')
        ->assertReturned(fn (array $r): bool => $r['precio'] === '35.00' && $r['empaque'] === '101.00' && $r['avisos'] === [])
        ->call('crearNuevo', [
            'codigo' => '7422999000055', 'nombre' => 'Jabón Protex 110 g', 'categoria' => (string) paCategoria(), 'forma' => 'Unidad',
            'tasa'   => '0.1500', 'de_empaque' => true, 'empaque' => 'Paquete', 'trae' => '3', 'codigo_unidad' => '', 'llegaron' => '2',
            'costo'  => '90.00', 'ganancia' => '15', 'ganancia_empaque' => '12', 'precio' => '', 'precio_empaque' => '',
        ])
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    $paquete = Variante::query()->whereNotNull('variante_base_id')->firstOrFail();

    expect($paquete->ganancia)->toBe('12.00')
        ->and($paquete->precio_venta)->toBe('101.00');
});

it('Producto nuevo avisa con pérdida y el paquete más caro que sueltas, sin frenar', function (): void {
    Livewire::test(CreateEntrada::class)
        ->call('preciosDelNuevo', '90.00', '', '0.1500', '3', true, '', '25.00', '120.00', 'Paquete')
        ->assertReturned(fn (array $r): bool => $r['avisos'] === [
            'Se vende con pérdida: a L 25.00 y cuesta L 30.00 con ISV.',
            'Paquete de 3 a L 120.00 sale más caro que 3 sueltas (L 75.00).',
        ]);
});

// ── Lo que se vende con pérdida ──────────────────────────────────────────

it('la entrada que sube el costo de un precio a mano avisa que quedó con pérdida, y el Escritorio lo cuenta', function (): void {
    paGalleta(ganancia: null, precio: '7.00');

    $pantalla = Livewire::test(CreateEntrada::class)->call('agregarPorTexto', '10*'.PA_UNIDAD);
    $clave = array_key_first($pantalla->get('data.lineas'));

    // L 9.20 con ISV = L 8.00 sin ISV: el precio de L 7.00 ya no lo cubre.
    $pantalla->set("data.lineas.{$clave}.costo_unitario", '9.20')
        ->set('data.fecha_operacion', Carbon::today()->toDateString())
        ->call('create')
        ->assertHasNoErrors()
        ->assertNotified('Un producto quedó vendiéndose con pérdida');

    expect(Existencia::query()->conPerdida()->count())->toBe(1);

    Livewire::test(AvisosWidget::class)->assertSee('Con pérdida');
});

// ── Los nombres ──────────────────────────────────────────────────────────

it('Productos no deja otro con el mismo nombre aunque cambie la tilde', function (): void {
    paGalleta();

    Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'galleta maria 200 g',
            'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
            'categoria_id'     => paCategoria(),
        ])
        ->call('create')
        ->assertHasFormErrors(['nombre']);

    expect(Producto::query()->count())->toBe(1);
});
