<?php

declare(strict_types=1);

use App\Enums\ModoVenta;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Support\Dinero;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| EL FORMULARIO DEL SÚPER (14-dic-2026)
|--------------------------------------------------------------------------
| "Registrar productos debería de ser fácil y rápido… debería de haber para
| marcar cómo se compra". Una pantalla: el costo una vez, y por cada
| presentación ¿se vende?, ¿se compra?, su ganancia y su precio final.
|
|   Coca-Cola 500 ml · costo de la unidad L 13.80 con ISV (12.00 sin ISV)
|   Unidad con 20 %: 12 × 1.20 × 1.15 = 16.56 → al lempira, L 17.00
|   Fardo de 24 con 15 %: 288 × 1.15 × 1.15 = 380.88 → L 381.00
|   Costo del fardo con ISV: 288 × 1.15 = L 331.20
*/

function fsValor(string $valor): int
{
    $atributo = Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))
        ->where('nombre', 'Presentación')
        ->firstOrFail();

    return (int) AtributoValor::query()->where('atributo_id', $atributo->id)->where('valor', $valor)->value('id');
}

/**
 * @return Testable<CreateProducto>
 */
function fsCocaCola(): Testable
{
    $unidad = fsValor('Unidad');
    $fardo = fsValor('Fardo');

    $pantalla = Livewire::test(CreateProducto::class)
        ->set('data.nombre', 'Coca-Cola 500 ml')
        ->set('data.categoria_id', Categoria::query()->value('id'))
        ->set('data.tasa_isv_general', '0.1500')
        ->set("data.marcas.{$fardo}.vende", true);

    $pantalla->set("data.marcas.{$fardo}.compra", true);

    $filaFardo = fsFila($pantalla, $fardo);
    $filaUnidad = fsFila($pantalla, $unidad);

    // El costo como viene en la factura: el fardo. La unidad sale sola.
    return $pantalla->set("data.matriz.{$filaFardo}.factor_base", '24')
        ->set("data.matriz.{$filaFardo}.costo_isv", '331.20')
        ->set("data.matriz.{$filaUnidad}.ganancia", '20')
        ->set("data.matriz.{$filaFardo}.ganancia", '15');
}

/**
 * @param Testable<CreateProducto>|Testable<EditProducto> $pantalla
 */
function fsFila(Testable $pantalla, int $presentacion): string
{
    foreach ((array) $pantalla->get('data.matriz') as $clave => $fila) {
        if (in_array($presentacion, (array) ($fila['valores'] ?? []), true)) {
            return (string) $clave;
        }
    }

    throw new RuntimeException("No hay fila de la presentación {$presentacion}.");
}

function fsVariante(Producto $producto, string $presentacion): Variante
{
    return Variante::query()
        ->where('producto_id', $producto->id)
        ->whereHas('valores', fn ($q) => $q->whereKey(fsValor($presentacion)))
        ->firstOrFail();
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

it('el costo se escribe una vez y cada presentación lleva su ganancia y su precio final', function (): void {
    $pantalla = fsCocaCola();
    $unidad = fsFila($pantalla, fsValor('Unidad'));
    $fardo = fsFila($pantalla, fsValor('Fardo'));

    expect(Dinero::redondear($pantalla->get("data.matriz.{$unidad}.costo")))->toBe('12.00')
        ->and(Dinero::redondear($pantalla->get("data.matriz.{$fardo}.costo")))->toBe('288.00')
        ->and(Dinero::redondear($pantalla->get("data.matriz.{$unidad}.precio_venta")))->toBe('17.00')
        ->and(Dinero::redondear($pantalla->get("data.matriz.{$fardo}.precio_venta")))->toBe('381.00');

    $pantalla->assertSet("data.matriz.{$fardo}.costo_isv", '331.20')
        ->assertSee('Costo con ISV')
        ->assertSet("data.matriz.{$unidad}.costo_isv", '13.80');

    $pantalla->call('create')->assertHasNoFormErrors();

    $producto = Producto::query()->where('nombre', 'Coca-Cola 500 ml')->firstOrFail();

    expect((string) fsVariante($producto, 'Unidad')->precio_venta)->toBe('17.00')
        ->and((string) fsVariante($producto, 'Fardo')->precio_venta)->toBe('381.00')
        ->and((string) fsVariante($producto, 'Fardo')->factor_base)->toBe('24.000')
        ->and(fsVariante($producto, 'Fardo')->se_vende)->toBeTrue()
        ->and(fsVariante($producto, 'Fardo')->se_compra)->toBeTrue();
});

it('lo que solo se compra no pide precio y no sale en caja ni en la vitrina', function (): void {
    $paquete = fsValor('Paquete');

    $pantalla = Livewire::test(CreateProducto::class)
        ->set('data.nombre', 'Galleta Chiky')
        ->set('data.categoria_id', Categoria::query()->value('id'))
        ->set("data.marcas.{$paquete}.compra", true);

    $fila = fsFila($pantalla, $paquete);
    $unidad = fsFila($pantalla, fsValor('Unidad'));

    $pantalla->set("data.matriz.{$unidad}.costo_isv", '4.60')
        ->set("data.matriz.{$fila}.factor_base", '3')
        ->set("data.matriz.{$unidad}.ganancia", '20')
        ->set("data.matriz.{$fila}.precio_venta", null)
        ->assertSet("data.matriz.{$fila}.se_vende", false)
        ->assertSet("data.matriz.{$fila}.se_compra", true)
        ->assertSee('Solo se compra')
        ->assertSee('solo se compra')
        ->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->where('nombre', 'Galleta Chiky')->firstOrFail();
    $variante = fsVariante($producto, 'Paquete');

    expect($variante->se_vende)->toBeFalse()
        ->and($variante->se_compra)->toBeTrue()
        ->and((string) $variante->precio_venta)->toBe('0.00');

    // En la caja no sale; en Entradas, sí.
    turnoAbierto();
    $caja = Livewire::test(PuntoDeVentaPage::class)->set('busqueda', 'chiky');

    expect(array_column($caja->instance()->resultados(), 'id'))->not->toContain($variante->id)
        ->and(array_keys(EntradaForm::buscar('chiky')))->toContain($variante->id);
});

it('al editar abre con las marcas, el costo de arriba y quita una presentación al desmarcarla', function (): void {
    fsCocaCola()->call('create');
    $producto = Producto::query()->where('nombre', 'Coca-Cola 500 ml')->firstOrFail();
    $fardo = fsValor('Fardo');

    $pantalla = Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertSet("data.marcas.{$fardo}", ['vende' => true, 'compra' => true])
        ->assertSet('data.matriz.0.costo_isv', '13.80')
        ->assertSet('data.sabores_on', false);

    // Se vende y se compra: apagar las dos la quita.
    $pantalla->set("data.marcas.{$fardo}.vende", false)
        ->set("data.marcas.{$fardo}.compra", false)
        ->call('save')
        ->assertHasNoFormErrors();

    expect(fsVariante($producto, 'Fardo')->activo)->toBeFalse()
        ->and(fsVariante($producto, 'Unidad')->activo)->toBeTrue();
});

it('«Se vende por libra» cambia el tipo y la unidad, sin perder el nombre', function (): void {
    Livewire::test(CreateProducto::class)
        ->set('data.nombre', 'Frijol rojo')
        ->call('cambiarTipo', 'granel')
        ->assertSet('data.tipo_producto_id', TipoProducto::query()->where('slug', 'granel')->value('id'))
        ->assertSet('data.unidad_id', Unidad::query()->where('nombre', 'Libra')->value('id'))
        ->assertSet('data.nombre', 'Frijol rojo')
        ->assertSee('Libra')
        ->assertSee('Se vende por unidad');
});

it('el combo tiene su botón en la lista y abre con su tipo', function (): void {
    Livewire::test(ListProductos::class)->assertActionVisible('nuevoCombo');

    Livewire::withQueryParams(['combo' => 1]);

    Livewire::test(CreateProducto::class)
        ->assertSet('esCombo', true)
        ->assertSet('data.es_surtido', true)
        ->assertSee('Nuevo combo')
        ->assertSee('Código y precio');
});

it('se registra sin costo con la ganancia; la caja no lo vende a L 0 y la entrada le pone el precio', function (): void {
    $fardo = fsValor('Fardo');

    $pantalla = Livewire::test(CreateProducto::class)
        ->set('data.nombre', 'Coca-Cola 3 litros')
        ->set('data.categoria_id', Categoria::query()->value('id'))
        ->set('data.marcas.'.fsValor('Unidad').'.compra', false)
        ->set("data.marcas.{$fardo}.vende", true);

    $pantalla->set("data.marcas.{$fardo}.compra", true);

    $unidad = fsFila($pantalla, fsValor('Unidad'));
    $filaFardo = fsFila($pantalla, $fardo);

    $pantalla->set("data.matriz.{$filaFardo}.factor_base", '6')
        ->set("data.matriz.{$unidad}.ganancia", '15')
        ->set("data.matriz.{$filaFardo}.ganancia", '12')
        ->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->where('nombre', 'Coca-Cola 3 litros')->firstOrFail();
    $laUnidad = fsVariante($producto, 'Unidad');

    expect((string) $laUnidad->precio_venta)->toBe('0.00')
        ->and($laUnidad->se_compra)->toBeFalse();

    // En Entradas sale solo el fardo: así se compra.
    expect(array_keys(EntradaForm::buscar('coca-cola 3')))->toBe([fsVariante($producto, 'Fardo')->id]);

    // En caja no se regala.
    turnoAbierto();
    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $laUnidad->id)
        ->assertSet('lineas', []);
});

it('sin precio ni ganancia no deja guardar', function (): void {
    Livewire::test(CreateProducto::class)
        ->set('data.nombre', 'Sin precio')
        ->set('data.categoria_id', Categoria::query()->value('id'))
        ->call('create')
        ->assertHasFormErrors();

    expect(Producto::query()->where('nombre', 'Sin precio')->exists())->toBeFalse();
});

it('los precios se cambian desde la tabla, con su ganancia o fijos', function (): void {
    fsCocaCola()->call('create');
    $producto = Producto::query()->where('nombre', 'Coca-Cola 500 ml')->firstOrFail();
    $unidad = fsVariante($producto, 'Unidad');
    $fardo = fsVariante($producto, 'Fardo');

    Livewire::test(ListProductos::class)
        ->assertCanSeeTableRecords([$producto])
        ->assertSee('L 381.00')
        ->assertDontSee('Abarrote por presentación')
        ->callTableAction('actualizarPrecios', $producto, data: [
            'ganancia' => [$unidad->id => '25', $fardo->id => null],
            'precio'   => [$unidad->id => '18.00', $fardo->id => '390.00'],
        ])
        ->assertHasNoTableActionErrors();

    expect((string) $unidad->refresh()->precio_venta)->toBe('18.00')
        ->and((string) $fardo->refresh()->precio_venta)->toBe('390.00')
        ->and($fardo->ganancia)->toBeNull();
});

it('«se compra» nace apagado; sin ninguna marcada, Entradas recibe la unidad', function (): void {
    Livewire::test(CreateProducto::class)
        ->assertSet('data.marcas.'.fsValor('Unidad'), ['vende' => true, 'compra' => false])
        ->set('data.nombre', 'Jabon Zote')
        ->set('data.categoria_id', Categoria::query()->value('id'))
        ->set('data.matriz.0.precio_venta', '25.00')
        ->call('create')
        ->assertHasNoFormErrors();

    $unidad = fsVariante(Producto::query()->where('nombre', 'like', '%Zote%')->firstOrFail(), 'Unidad');

    expect($unidad->se_compra)->toBeFalse()
        ->and(array_keys(EntradaForm::buscar('zote')))->toBe([$unidad->id]);
});

it('la caja surtida sugiere con la ganancia de la caja que trae lo mismo', function (): void {
    $caja = fsValor('Caja');

    $pantalla = Livewire::test(CreateProducto::class)
        ->set('data.nombre', 'Malteada de prueba')
        ->set('data.categoria_id', Categoria::query()->value('id'))
        ->set('data.tasa_isv_general', '0.0000')
        ->set("data.marcas.{$caja}.vende", true);

    $unidad = fsFila($pantalla, fsValor('Unidad'));
    $fila = fsFila($pantalla, $caja);

    // 10 × 24 = 240 · al 11 %: 266.40 → 266.00 (al 15 % de la unidad serían 276.00).
    $pantalla->set("data.matriz.{$unidad}.costo_isv", '10.00')
        ->set("data.matriz.{$unidad}.ganancia", '15')
        ->set("data.matriz.{$fila}.factor_base", '24')
        ->set("data.matriz.{$fila}.ganancia", '11')
        ->set('data.sabores_on', true)
        ->set('data.libres.'.Atributo::query()->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))->where('valores_libres', true)->value('id'), ['VAINILLA', 'FRESA'])
        ->set('data.surtida_activa', true)
        ->set('data.surtida_total', '24')
        ->assertSee('sugerido <strong class="tabular-nums">L 266.00</strong>', false);
});

it('el combo toma el ISV y el costo de lo que trae, y sin uno de sus productos no se vende', function (): void {
    foreach (['Champu prueba' => '60.00', 'Acondicionador prueba' => '55.00'] as $nombre => $precio) {
        Livewire::test(CreateProducto::class)
            ->set('data.nombre', $nombre)
            ->set('data.categoria_id', Categoria::query()->value('id'))
            ->set('data.matriz.0.precio_venta', $precio)
            ->call('create')
            ->assertHasNoFormErrors();
    }

    $champu = fsVariante(Producto::query()->where('nombre', 'like', '%Champu prueba%')->firstOrFail(), 'Unidad');
    $acondicionador = fsVariante(Producto::query()->where('nombre', 'like', '%Acondicionador prueba%')->firstOrFail(), 'Unidad');

    Livewire::withQueryParams(['combo' => 1]);

    Livewire::test(CreateProducto::class)
        ->set('data.nombre', 'Combo champu y acondicionador')
        ->set('data.categoria_id', Categoria::query()->value('id'))
        ->set('data.tasa_isv_general', '0.0000')
        ->set('data.componentes', [
            'a' => ['componente_id' => $champu->id, 'cantidad' => '1', 'medida' => '700'],
            'b' => ['componente_id' => $acondicionador->id, 'cantidad' => '1', 'medida' => '300'],
        ])
        // Los dos pagan 15 %: el combo también, sin elegirlo.
        ->assertSet('data.tasa_isv_general', '0.1500')
        ->assertSee('sueltos se venden a')
        ->assertSee('L 115.00')
        ->set('data.matriz.0.precio_venta', '105.00')
        ->call('create')
        ->assertHasNoFormErrors();

    $combo = Variante::query()->whereHas('producto', fn ($q) => $q->where('nombre', 'like', '%Combo champu%'))->firstOrFail();

    expect((string) $combo->tasa_isv)->toBe('0.1500')
        // El tamaño de cada uno queda guardado para repartir el costo por ml.
        ->and($combo->componentes()->pluck('medida')->map(fn ($m): string => (string) $m)->all())->toBe(['700.000', '300.000']);

    // Sin existencia de lo que trae, la caja no lo arma.
    turnoAbierto();
    Livewire::test(PuntoDeVentaPage::class)
        ->call('agregar', $combo->id)
        ->assertSet('lineas', []);
});
