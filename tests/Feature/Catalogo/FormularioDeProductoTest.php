<?php

declare(strict_types=1);

use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Support\Negocio;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| EL FORMULARIO DE PRODUCTO HABLA EL IDIOMA DEL NEGOCIO (13-oct-2026)
|--------------------------------------------------------------------------
| "Mejorar el diseño": la abarrotería veía «Ej: Latte» y la cafetería tres
| columnas de inventario vacías en la matriz. Lo que cambia sale de
| config/pos.php y de las capacidades del negocio, nunca de su nombre (§1.1).
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('en la cafetería la matriz no muestra las columnas de inventario', function (): void {
    $variante = unaVariante();

    Livewire::test(EditProducto::class, ['record' => $variante->producto->getRouteKey()])
        ->assertOk()
        ->assertSee('Precio venta')
        ->assertDontSee('Es empaque de')
        ->assertDontSee('Cuántas trae');
});

it('esconder la columna no apaga el control de existencia que ya tenía la variante', function (): void {
    // El café en grano de la demo lleva existencia (lección #28). Guardarlo
    // desde la cafetería no puede borrarle eso en silencio.
    $variante = unaVariante();
    $variante->update(['controla_existencia' => true]);

    Livewire::test(EditProducto::class, ['record' => $variante->producto->getRouteKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($variante->refresh()->controla_existencia)->toBeTrue();
});

it('en la abarrotería la matriz sí trae presentaciones e inventario', function (): void {
    config(['pos.negocio' => 'abarroteria']);
    $this->seed(PerfilAbarroteriaSeeder::class);

    $variante = unaVariante();

    Livewire::test(EditProducto::class, ['record' => $variante->producto->getRouteKey()])
        ->assertOk()
        // 14-dic-2026: una pantalla; una fila por presentación, con lo que
        // se vende y lo que se compra.
        ->assertSee('Presentaciones, códigos y precios')
        ->assertSee('¿Se vende?')
        ->assertSee('¿Se compra?')
        ->assertSee('Trae')
        // 5-dic-2026: el inventario es del producto, arriba de la tabla.
        ->assertSee('Lleva inventario')
        ->assertSee('Ganancia %');
});

it('los ejemplos del formulario son del negocio, no de la cafetería', function (): void {
    config(['pos.negocio' => 'abarroteria']);

    Livewire::test(CreateProducto::class)
        ->assertOk()
        ->assertSee('Ej: Coca-Cola 600 ml')
        ->assertDontSee('Ej: Latte');
});

it('el súper no pide marca; la cafetería sí (5-dic-2026)', function (): void {
    Livewire::test(CreateProducto::class)
        ->assertFormFieldVisible('marca_id');

    config(['pos.negocio' => 'abarroteria']);

    Livewire::test(CreateProducto::class)
        ->assertFormFieldHidden('marca_id');
});

it('todos los negocios definen los mismos textos: agregar uno no rompe un formulario', function (): void {
    /** @var array<string, array<string, mixed>> $negocios */
    $negocios = config('pos.negocios');
    $referencia = array_keys($negocios['cafeteria']['textos']);
    sort($referencia);

    foreach (Negocio::disponibles() as $clave) {
        $textos = array_keys($negocios[$clave]['textos']);
        sort($textos);

        expect($textos)->toBe($referencia, "A «{$clave}» le faltan textos en config/pos.php");
        expect(Negocio::de($clave)->descripcion())->not->toBe('');
    }
});

// ── Una sola página, matriz automática (14-oct-2026) ─────────────────────

it('al elegir un artículo simple la matriz ya trae su fila: solo falta el precio', function (): void {
    config(['pos.negocio' => 'abarroteria']);
    $this->seed(PerfilAbarroteriaSeeder::class);

    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm(['tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id]);

    /** @var array<string, array<string, mixed>> $matriz */
    $matriz = $pantalla->get('data.matriz');

    expect($matriz)->toHaveCount(1)
        ->and(array_values($matriz)[0]['clave'])->toBe('');
});

it('al elegir abarrote viene marcada la unidad, y marcar el fardo agrega su fila sin perder el precio', function (): void {
    config(['pos.negocio' => 'abarroteria']);
    $this->seed(PerfilAbarroteriaSeeder::class);

    $abarrote = TipoProducto::where('slug', 'abarrote')->firstOrFail();
    $presentacion = Atributo::query()->where('tipo_producto_id', $abarrote->id)->where('nombre', 'Presentación')->firstOrFail();
    $unidad = AtributoValor::query()->where('atributo_id', $presentacion->id)->where('valor', 'Unidad')->firstOrFail();
    $fardo = AtributoValor::query()->where('atributo_id', $presentacion->id)->where('valor', 'Fardo')->firstOrFail();

    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm(['tipo_producto_id' => $abarrote->id]);

    expect($pantalla->get("data.valores.{$presentacion->id}"))->toBe([$unidad->id]);

    $clave = array_key_first($pantalla->get('data.matriz'));
    $pantalla->set("data.matriz.{$clave}.precio_venta", '25.00')
        ->set("data.valores.{$presentacion->id}", [$unidad->id, $fardo->id]);

    $filas = collect(array_values($pantalla->get('data.matriz')));

    expect($filas)->toHaveCount(2)
        ->and($filas->firstWhere('nombre', 'Unidad')['precio_venta'])->toBe('25.00')
        // El fardo nace enganchado a la unidad, con «Cuántas trae» por llenar:
        // el sistema no adivina si es de 12 o de 24.
        ->and($filas->firstWhere('nombre', 'Fardo')['base'])->toBe((string) $unidad->id)
        ->and($filas->firstWhere('nombre', 'Fardo')['factor_base'])->toBeNull();
});

it('no deja guardar un fardo enganchado sin decir cuántas trae', function (): void {
    config(['pos.negocio' => 'abarroteria']);
    $this->seed(PerfilAbarroteriaSeeder::class);

    $abarrote = TipoProducto::where('slug', 'abarrote')->firstOrFail();
    $presentacion = Atributo::query()->where('tipo_producto_id', $abarrote->id)->where('nombre', 'Presentación')->firstOrFail();
    $ids = AtributoValor::query()->where('atributo_id', $presentacion->id)->whereIn('valor', ['Unidad', 'Fardo'])->pluck('id')->all();

    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'Coca-Cola 600 ml',
            'tipo_producto_id' => $abarrote->id,
            'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        ])
        ->set("data.valores.{$presentacion->id}", $ids);

    foreach (array_keys($pantalla->get('data.matriz')) as $clave) {
        $pantalla->set("data.matriz.{$clave}.precio_venta", '25.00');
    }

    $pantalla->call('create')->assertHasFormErrors();

    expect(Producto::query()->where('nombre', 'Coca-Cola 600 ml')->exists())->toBeFalse();

    // Con «Cuántas trae» 12, se guarda y el fardo descuenta de la unidad.
    foreach ($pantalla->get('data.matriz') as $clave => $fila) {
        if ($fila['nombre'] === 'Fardo') {
            $pantalla->set("data.matriz.{$clave}.factor_base", '12');
        }
    }

    $pantalla->call('create')->assertHasNoFormErrors();

    $producto = Producto::query()->where('nombre', 'Coca-Cola 600 ml')->firstOrFail();
    $fardo = $producto->variantes()->where('nombre_variante', 'Fardo')->firstOrFail();

    expect($fardo->factor_base)->toBe('12.000')
        ->and($fardo->base?->nombre_variante)->toBe('Unidad');
});

it('se guarda un producto completo desde la página única', function (): void {
    config(['pos.negocio' => 'abarroteria']);
    $this->seed(PerfilAbarroteriaSeeder::class);

    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'Aceite Clover 750 ml',
            'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
            'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        ]);

    $clave = array_key_first($pantalla->get('data.matriz'));

    $pantalla->set("data.matriz.{$clave}.precio_venta", '68.00')
        // Con inventario el código es uno, del producto (5-dic-2026).
        ->set('data.codigo_producto', '7421000112233')
        ->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->where('nombre', 'Aceite Clover 750 ml')->firstOrFail();

    expect($producto->slug)->toBe('aceite-clover-750-ml')
        ->and($producto->unidad?->nombre)->toBe('Unidad')
        ->and($producto->variantes()->count())->toBe(1)
        ->and($producto->variantes()->firstOrFail()->precio_venta)->toBe('68.00')
        ->and($producto->variantes()->firstOrFail()->codigoPrincipal()->value('codigo'))->toBe('7421000112233');
});

it('la categoría se ve con su rama: «Granos básicos › Frijoles»', function (): void {
    config(['pos.negocio' => 'abarroteria']);
    $this->seed(PerfilAbarroteriaSeeder::class);

    Livewire::test(CreateProducto::class)
        ->assertSee('Nuevo producto')
        ->assertSee('Granos básicos › Frijoles');
});
