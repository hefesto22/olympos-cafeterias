<?php

declare(strict_types=1);

use App\Domain\Exceptions\CatalogoException;
use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\LineaDeEntrada;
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
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| MATRIZ: CÓDIGOS DE BARRA Y PRESENTACIONES (13-oct-2026)
|--------------------------------------------------------------------------
| La abarrotería carga en la matriz lo que antes no se podía cargar desde el
| panel: el código de barras de cada presentación, y de cuál descuenta el
| fardo. Se prueba el servicio que traduce la matriz, que es donde viven las
| reglas; el formulario solo las muestra.
*/

function valorDePresentacion(string $valor): int
{
    $atributo = Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))
        ->where('nombre', 'Presentación')
        ->firstOrFail();

    return (int) AtributoValor::query()->where('atributo_id', $atributo->id)->where('valor', $valor)->value('id');
}

function productoDeMatriz(string $nombre = 'Coca-Cola 600 ml'): Producto
{
    return Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(4)),
        'activo'           => true,
    ]);
}

/**
 * @param array<string, mixed> $extra
 *
 * @return array<string, mixed>
 */
function filaDeMatriz(string $presentacion, string $precio, array $extra = []): array
{
    $id = valorDePresentacion($presentacion);

    return [
        'clave'               => (string) $id,
        'valores'             => [$id],
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
        ...$extra,
    ];
}

/**
 * @param array<int, array<string, mixed>> $filas
 */
function guardarMatriz(Producto $producto, array $filas): void
{
    app(GuardarMatrizVariantesService::class)->guardar($producto, $filas);
}

function varianteDe(Producto $producto, string $presentacion): Variante
{
    return Variante::query()
        ->where('producto_id', $producto->id)
        ->where('clave_atributos', (string) valorDePresentacion($presentacion))
        ->firstOrFail();
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
});

it('el fardo queda enganchado a la unidad con su factor, y cada uno con su código', function (): void {
    $producto = productoDeMatriz();
    $unidad = (string) valorDePresentacion('Unidad');

    guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['codigo' => '7421001234560', 'base' => null]),
        filaDeMatriz('Fardo', '550.00', ['codigo' => '17421001234567', 'base' => $unidad, 'factor_base' => '24']),
    ]);

    $suelta = varianteDe($producto, 'Unidad');
    $fardo = varianteDe($producto, 'Fardo');

    expect($fardo->variante_base_id)->toBe($suelta->id)
        ->and($fardo->factor_base)->toBe('24.000')
        ->and($suelta->variante_base_id)->toBeNull()
        ->and($suelta->codigoPrincipal()->value('codigo'))->toBe('7421001234560')
        ->and($fardo->codigoPrincipal()->value('codigo'))->toBe('17421001234567');
});

it('el UPC-A que se escanea en la matriz se guarda ya como EAN-13', function (): void {
    $producto = productoDeMatriz('Corn Flakes 500 g');

    guardarMatriz($producto, [filaDeMatriz('Unidad', '95.00', ['codigo' => '038000199226'])]);

    expect(varianteDe($producto, 'Unidad')->codigoPrincipal()->value('codigo'))->toBe('0038000199226');
});

it('rechaza un código que ya tiene otro producto, diciendo cuál, y no guarda nada', function (): void {
    $pepsi = productoDeMatriz('Pepsi 600 ml');
    guardarMatriz($pepsi, [filaDeMatriz('Unidad', '22.00', ['codigo' => '7421009999990'])]);

    $coca = productoDeMatriz();

    expect(fn () => guardarMatriz($coca, [filaDeMatriz('Unidad', '25.00', ['codigo' => '7421009999990'])]))
        ->toThrow(CatalogoException::class, 'Pepsi 600 ml');

    // Todo o nada: ni la variante de la Coca quedó a medias.
    expect(Variante::query()->where('producto_id', $coca->id)->count())->toBe(0)
        ->and(CodigoBarra::query()->where('codigo', '7421009999990')->count())->toBe(1);
});

it('rechaza el mismo código escrito en dos filas del producto', function (): void {
    $producto = productoDeMatriz();

    expect(fn () => guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['codigo' => '7421001234560']),
        filaDeMatriz('Fardo', '550.00', ['codigo' => '7421001234560']),
    ]))->toThrow(CatalogoException::class, 'dos presentaciones');
});

it('cambiar el código deja el viejo como secundario: la etiqueta vieja sigue escaneando', function (): void {
    $producto = productoDeMatriz();
    guardarMatriz($producto, [filaDeMatriz('Unidad', '25.00', ['codigo' => '7421001234560'])]);
    guardarMatriz($producto, [filaDeMatriz('Unidad', '25.00', ['codigo' => '7421001234577'])]);

    $suelta = varianteDe($producto, 'Unidad');

    expect($suelta->codigoPrincipal()->value('codigo'))->toBe('7421001234577')
        ->and($suelta->codigosBarra()->pluck('codigo')->sort()->values()->all())->toBe(['7421001234560', '7421001234577']);
});

it('una matriz sin la columna de código no toca los códigos que ya había', function (): void {
    $producto = productoDeMatriz();
    guardarMatriz($producto, [filaDeMatriz('Unidad', '25.00', ['codigo' => '7421001234560'])]);

    // Como la guardaba el formulario antes del 13-oct-2026.
    guardarMatriz($producto, [filaDeMatriz('Unidad', '26.00')]);

    expect(varianteDe($producto, 'Unidad')->codigoPrincipal()->value('codigo'))->toBe('7421001234560');
});

it('no deja encadenar presentaciones: la base tiene que llevar su propia existencia', function (): void {
    $producto = productoDeMatriz();
    $unidad = (string) valorDePresentacion('Unidad');
    $fardo = (string) valorDePresentacion('Fardo');

    expect(fn () => guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['base' => null]),
        filaDeMatriz('Fardo', '550.00', ['base' => $unidad, 'factor_base' => '24']),
        filaDeMatriz('Caja', '2000.00', ['base' => $fardo, 'factor_base' => '4']),
    ]))->toThrow(InventarioException::class, 'ya descuenta de otra');
});

it('no engancha una presentación que tiene existencia propia: quedaría huérfana', function (): void {
    $producto = productoDeMatriz();
    guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['base' => null]),
        filaDeMatriz('Fardo', '550.00', ['base' => null]),
    ]);

    // Al fardo le entraron 3 como si fuera un producto aparte.
    app(RegistrarEntradaService::class)->registrar(
        laTienda(),
        elCajero(),
        Carbon::today(),
        [new LineaDeEntrada(varianteDe($producto, 'Fardo')->id, '3', '300.00')],
    );

    expect(fn () => guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['base' => null]),
        filaDeMatriz('Fardo', '550.00', ['base' => (string) valorDePresentacion('Unidad'), 'factor_base' => '24']),
    ]))->toThrow(InventarioException::class, 'existencia propia');
});

it('desenganchar el fardo lo devuelve a factor 1', function (): void {
    $producto = productoDeMatriz();
    $unidad = (string) valorDePresentacion('Unidad');

    guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['base' => null]),
        filaDeMatriz('Fardo', '550.00', ['base' => $unidad, 'factor_base' => '24']),
    ]);

    guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['base' => null]),
        filaDeMatriz('Fardo', '550.00', ['base' => null, 'factor_base' => '24']),
    ]);

    $fardo = varianteDe($producto, 'Fardo');

    expect($fardo->variante_base_id)->toBeNull()
        ->and($fardo->factor_base)->toBe('1.000');
});

it('el formulario del producto abre con códigos y presentaciones, y guarda sin perderlos', function (): void {
    config(['pos.negocio' => 'abarroteria']);
    Filament\Facades\Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());

    $producto = productoDeMatriz();
    $unidad = (string) valorDePresentacion('Unidad');

    guardarMatriz($producto, [
        filaDeMatriz('Unidad', '25.00', ['codigo' => '7421001234560', 'base' => null]),
        filaDeMatriz('Fardo', '550.00', ['codigo' => '17421001234567', 'base' => $unidad, 'factor_base' => '24']),
    ]);

    Livewire\Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertOk()
        ->assertSee('Presentaciones, códigos y precios')
        ->assertSee('Código de barras')
        ->assertSee('Fardo')
        ->call('save')
        ->assertHasNoFormErrors();

    $fardo = varianteDe($producto, 'Fardo');

    // 5-dic-2026: con inventario el código es uno, del producto. El del
    // fardo baja a secundario: sigue escaneando como fardo.
    expect($fardo->variante_base_id)->toBe(varianteDe($producto, 'Unidad')->id)
        ->and($fardo->factor_base)->toBe('24.000')
        ->and(varianteDe($producto, 'Unidad')->codigoPrincipal()->value('codigo'))->toBe('7421001234560')
        ->and(CodigoBarra::query()->where('codigo', '17421001234567')->value('variante_id'))->toBe($fardo->id);
});
