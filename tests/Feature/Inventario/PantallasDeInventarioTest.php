<?php

declare(strict_types=1);

use App\Enums\EstadoEntrada;
use App\Filament\Resources\Entradas\EntradaResource;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Entradas\Pages\ViewEntrada;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Filament\Resources\Kardex\KardexResource;
use App\Filament\Resources\Kardex\Pages\ListKardex;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| LAS PANTALLAS DEL INVENTARIO
|--------------------------------------------------------------------------
| InventarioTest prueba el dinero. Esto prueba que la dueña LLEGUE a él desde
| el panel: registrar la entrada del camión, anularla, ajustar lo contado y
| leer el kardex. Los tres bugs de la pantalla de venta (pos-pantalla-venta)
| salieron de esta capa, no del servicio.
*/

function articuloConInventario(string $nombre = 'Coca-Cola 600 ml', ?string $codigo = null): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(4)),
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => '25.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    if ($codigo !== null) {
        CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);
    }

    return $variante;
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

it('registra la entrada desde el formulario y la existencia sube', function (): void {
    $coca = articuloConInventario();
    $embotelladora = Proveedor::create(['nombre' => 'Embotelladora']);

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion'     => Carbon::today()->toDateString(),
            'proveedor_id'        => $embotelladora->id,
            'documento_proveedor' => '000-001-01-00004567',
            'lineas'              => [
                ['variante_id' => $coca->id, 'cantidad' => '24', 'costo_unitario' => '12.50'],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $entrada = Entrada::query()->firstOrFail();

    expect($entrada->total)->toBe('300.00')
        ->and($entrada->proveedor)->toBe('Embotelladora')
        ->and($entrada->proveedor_id)->toBe($embotelladora->id)
        ->and(Existencia::query()->where('variante_id', $coca->id)->value('cantidad'))->toBe('24.000');
});

it('el formulario dice lo que hace y muestra el subtotal de cada línea', function (): void {
    $coca = articuloConInventario();

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'lineas' => [['variante_id' => $coca->id, 'cantidad' => '24', 'costo_unitario' => '12.50']],
        ])
        ->assertSee('Registrar entrada')
        ->assertSee('Total cargado')
        ->assertSee('L 300.00');
});

it('la presentación se dice con palabras: «Fardo de 24 unidades», no «×24»', function (): void {
    // 14-oct-2026: "no es entendible el x100". El buscador y la celda del
    // subtotal dicen cuánto entra al estante y a cuánto sale cada unidad.
    $coca = articuloConInventario();
    $fardo = Variante::create([
        'producto_id'         => $coca->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'fardo',
        'nombre_variante'     => 'Fardo',
        'precio_venta'        => '550.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
        'variante_base_id'    => $coca->id,
        'factor_base'         => '24',
    ]);

    expect(EntradaForm::buscar('coca'))->toContain('Coca-Cola 600 ml · Fardo de 24 unidades')
        ->and(EntradaForm::etiquetaDe($fardo->id))->not->toContain('×');

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'lineas' => [['variante_id' => $fardo->id, 'cantidad' => '10', 'costo_unitario' => '300.00']],
        ])
        ->assertSee('L 3,000.00')
        // 5-dic-2026: corto. Lo que sale cada unidad del fardo.
        ->assertSee('L 12.50/u')
        ->assertSee('1 producto · Total cargado');
});

it('el formulario no deja registrar una entrada vacía', function (): void {
    Livewire::test(CreateEntrada::class)
        ->fillForm(['fecha_operacion' => Carbon::today()->toDateString(), 'lineas' => []])
        ->call('create')
        ->assertHasFormErrors(['lineas']);

    expect(Entrada::query()->count())->toBe(0);
});

it('el buscador de la entrada encuentra por código de barras escaneado', function (): void {
    $coca = articuloConInventario(codigo: '7421001234560');
    articuloConInventario('Pepsi 600 ml');

    expect(EntradaForm::buscar('7421001234560'))->toBe([$coca->id => 'Coca-Cola 600 ml'])
        ->and(EntradaForm::buscar('pepsi'))->toHaveCount(1);
});

it('anula la entrada desde su detalle, con motivo', function (): void {
    $coca = articuloConInventario();

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [['variante_id' => $coca->id, 'cantidad' => '10', 'costo_unitario' => '12.50']],
        ])
        ->call('create');

    $entrada = Entrada::query()->firstOrFail();

    Livewire::test(ViewEntrada::class, ['record' => $entrada->getRouteKey()])
        ->callAction('anular', data: ['motivo' => 'Era de la otra tienda'])
        ->assertHasNoActionErrors();

    expect($entrada->refresh()->estado)->toBe(EstadoEntrada::Anulada)
        ->and(Existencia::query()->where('variante_id', $coca->id)->value('cantidad'))->toBe('0.000');
});

it('ajusta la existencia desde el listado y queda en el kardex', function (): void {
    $coca = articuloConInventario();

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [['variante_id' => $coca->id, 'cantidad' => '10', 'costo_unitario' => '12.50']],
        ])
        ->call('create');

    $existencia = Existencia::query()->firstOrFail();

    Livewire::test(ListExistencias::class)
        ->assertCanSeeTableRecords([$existencia])
        ->callTableAction('ajustar', $existencia, ['contada' => '8', 'motivo' => 'Merma', 'detalle' => 'Dos golpeadas'])
        ->assertHasNoTableActionErrors();

    expect($existencia->refresh()->cantidad)->toBe('8.000');

    Livewire::test(ListKardex::class)
        ->assertOk()
        ->assertSee('Merma: Dos golpeadas');
});

it('el listado muestra el precio de venta junto al costo, con el margen sin ISV', function (): void {
    // 13-oct-2026: "el costo es importante, dejémoslo" — y al lado, el precio.
    $coca = articuloConInventario(); // L 25.00 con ISV 15 %

    Variante::create([
        'producto_id'         => $coca->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'fardo',
        'nombre_variante'     => 'Fardo',
        'precio_venta'        => '550.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
        'variante_base_id'    => $coca->id,
        'factor_base'         => '24',
    ]);

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [['variante_id' => $coca->id, 'cantidad' => '10', 'costo_unitario' => '15.00']],
        ])
        ->call('create');

    // Base = 25.00 ÷ 1.15 = 21.7391 → (21.7391 − 15.00) ÷ 21.7391 = 31 %.
    // Sobre el total con ISV daría 40 %: el 15 % del SAR no es ganancia.
    Livewire::test(ListExistencias::class)
        ->assertOk()
        ->assertSee('Precio de venta')
        ->assertSee('L 25.00')
        ->assertSee('L 15.00')
        ->assertSee('Margen 31 %')
        ->assertDontSee('Margen 40')
        ->assertSee('también Fardo de 24 unidades');
});

it('sin entradas todavía no inventa un margen del 100 %', function (): void {
    $coca = articuloConInventario();

    // Desde el 5-dic-2026 el producto nace con su fila en cero.
    Existencia::query()->updateOrCreate(['tienda_id' => laTienda()->id, 'variante_id' => $coca->id], [
        'cantidad'       => '0',
        'costo_promedio' => '0',
        'valor'          => '0',
        'revisar'        => false,
    ]);

    Livewire::test(ListExistencias::class)
        ->assertOk()
        ->assertSee('L 25.00')
        ->assertDontSee('Margen');
});

it('en la cafetería el inventario no aparece en el menú (C1)', function (): void {
    config(['pos.negocio' => 'cafeteria']);

    expect(EntradaResource::shouldRegisterNavigation())->toBeFalse()
        ->and(ExistenciaResource::shouldRegisterNavigation())->toBeFalse()
        ->and(KardexResource::shouldRegisterNavigation())->toBeFalse();
});

it('en la abarrotería sí, y las existencias por revisar salen en la barra', function (): void {
    laTienda()->update(['permitir_existencia_negativa' => true]);
    $coca = articuloConInventario();

    Existencia::query()->updateOrCreate(['tienda_id' => laTienda()->id, 'variante_id' => $coca->id], [
        'cantidad' => '-2',
        'revisar'  => true,
    ]);

    expect(EntradaResource::shouldRegisterNavigation())->toBeTrue()
        ->and(ExistenciaResource::getNavigationBadge())->toBe('1');
});
