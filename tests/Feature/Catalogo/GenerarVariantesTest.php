<?php

declare(strict_types=1);

use App\Models\Atributo;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\GenerarVariantesService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| GENERADOR DE VARIANTES
|--------------------------------------------------------------------------
| La variante es la unidad real de negocio (§8.2): ahí viven el precio, el
| costo y el código de barras. Una variante duplicada son dos botones
| idénticos en la pantalla de venta y un inventario que no cuadra.
*/

/**
 * @param array<int, string> $nombresAtributos
 *
 * @return array{0: Producto, 1: array<int, array<int, int>>}
 */
function productoDePrueba(string $nombre, string $tipoSlug, array $nombresAtributos = []): array
{
    $tipo = TipoProducto::where('slug', $tipoSlug)->firstOrFail();

    $producto = Producto::create([
        'tipo_producto_id'     => $tipo->id,
        'categoria_id'         => Categoria::firstOrFail()->id,
        'unidad_id'            => Unidad::firstOrFail()->id,
        'nombre'               => $nombre,
        'slug'                 => Str::slug($nombre),
        'activo'               => true,
        'publicar_en_catalogo' => true,
    ]);

    $grupos = [];

    foreach ($nombresAtributos as $nombreAtributo) {
        $atributo = Atributo::where('tipo_producto_id', $tipo->id)
            ->where('nombre', $nombreAtributo)
            ->firstOrFail();

        $grupos[] = $atributo->valores()->pluck('id')->all();
    }

    return [$producto, $grupos];
}

/**
 * @return array<string, mixed>
 */
function datosBase(): array
{
    return [
        'precio_venta'        => '50.00',
        'costo'               => '15.0000',
        'tasa_isv'            => config('honduras.impuestos.isv.tasa_general'),
        'controla_existencia' => false,
        'activo'              => true,
    ];
}

/**
 * Helper en vez de $this->generador: dentro de un closure de Pest el $this
 * está tipado como TestCall, así que una propiedad dinámica hace fallar a
 * PHPStan nivel 7. Resolverlo con una función tipada es mejor que agregar
 * otra excepción a phpstan.neon (§9.B: la excepción se justifica, no se usa
 * para tapar código propio).
 */
function generador(): GenerarVariantesService
{
    return app(GenerarVariantesService::class);
}

beforeEach(function (): void {
    $this->seed(PerfilCafeteriaSeeder::class);
});

it('genera una variante por cada valor de un solo atributo', function (): void {
    [$producto, $grupos] = productoDePrueba('Latte de prueba', 'bebida-caliente', ['Tamaño']);

    $variantes = generador()->paraProducto($producto, $grupos, datosBase());

    expect($variantes)->toHaveCount(3)
        ->and($variantes->pluck('nombre_variante')->all())->toBe(['8 oz', '12 oz', '16 oz'])
        ->and($variantes->pluck('clave_atributos')->unique())->toHaveCount(3);
});

it('genera el producto cartesiano con dos atributos', function (): void {
    [$producto, $grupos] = productoDePrueba('Grano de prueba', 'empacado', ['Presentación', 'Molienda']);

    $variantes = generador()->paraProducto($producto, $grupos, datosBase());

    // 3 presentaciones × 2 moliendas.
    expect($variantes)->toHaveCount(6)
        ->and($variantes->pluck('sku')->unique())->toHaveCount(6);
});

it('crea una variante única implícita cuando el producto no tiene atributos', function (): void {
    [$producto, $grupos] = productoDePrueba('Croissant de prueba', 'reposteria');

    $variantes = generador()->paraProducto($producto, $grupos, datosBase());

    // §8.2: una dona sin tamaños se maneja igual que un latte con tres.
    expect($variantes)->toHaveCount(1)
        ->and($variantes->first()->clave_atributos)->toBe('')
        ->and($variantes->first()->nombre_variante)->toBeNull();
});

it('es idempotente: regenerar no duplica ni cambia el SKU', function (): void {
    [$producto, $grupos] = productoDePrueba('Americano de prueba', 'bebida-caliente', ['Tamaño']);

    $skusPrimeraVez = generador()->paraProducto($producto, $grupos, datosBase())
        ->pluck('sku')->sort()->values()->all();

    $skusSegundaVez = generador()->paraProducto($producto, $grupos, datosBase())
        ->pluck('sku')->sort()->values()->all();

    expect(Variante::where('producto_id', $producto->id)->count())->toBe(3)
        ->and($skusSegundaVez)->toBe($skusPrimeraVez);
});

it('ordena la clave para que la misma combinación en distinto orden sea una sola variante', function (): void {
    // Sin el sort() dentro de construirClaveAtributos, {7,3} y {3,7} crearían
    // dos variantes distintas del mismo producto físico.
    expect(Variante::construirClaveAtributos([7, 3]))
        ->toBe(Variante::construirClaveAtributos([3, 7]))
        ->and(Variante::construirClaveAtributos([7, 3]))->toBe('3-7')
        ->and(Variante::construirClaveAtributos([]))->toBe('');
});

it('la base de datos rechaza dos variantes con la misma combinación', function (): void {
    [$producto] = productoDePrueba('Latte duplicado', 'bebida-caliente');

    Variante::create([...datosBase(), 'producto_id' => $producto->id, 'sku' => 'DUP-1', 'clave_atributos' => '3-7']);

    // El único compuesto (producto_id, clave_atributos) es el cinturón real:
    // la validación en PHP es el tirante, pero la DB es la que no falla.
    expect(fn () => Variante::create([
        ...datosBase(),
        'producto_id'     => $producto->id,
        'sku'             => 'DUP-2',
        'clave_atributos' => '3-7',
    ]))->toThrow(QueryException::class);
});

it('respeta controla_existencia por variante, no por instalación (C1)', function (): void {
    [$latte, $gruposLatte] = productoDePrueba('Latte sin stock', 'bebida-caliente', ['Tamaño']);
    [$grano, $gruposGrano] = productoDePrueba('Grano con stock', 'empacado', ['Presentación', 'Molienda']);

    generador()->paraProducto($latte, $gruposLatte, [...datosBase(), 'controla_existencia' => false]);
    generador()->paraProducto($grano, $gruposGrano, [...datosBase(), 'controla_existencia' => true]);

    // El preparado y el empacado conviven en la misma instalación: uno lleva
    // kardex y el otro no. Esa mezcla es la prueba de §1.1.
    expect(Variante::conInventario()->count())->toBe(6)
        ->and(Variante::where('producto_id', $latte->id)->conInventario()->count())->toBe(0);
});
