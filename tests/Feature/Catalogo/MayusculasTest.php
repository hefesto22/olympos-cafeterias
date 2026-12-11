<?php

declare(strict_types=1);

use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\CodigoBarra;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Support\Mayusculas;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| TODO EN MAYÚSCULAS (6-dic-2026)
|--------------------------------------------------------------------------
| "Que todo sea en mayúsculas, menos los códigos de barras, ya que ahí vienen
| en minúsculas o mayúsculas." Es un ajuste de la tienda: la abarrotería lo
| trae encendido; apagado, todo queda como se escribe.
*/

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

function myEncender(): void
{
    laTienda()->update(['mayusculas' => true]);
}

it('con la tienda en mayúsculas, el producto se guarda así y el código de barras queda como viene', function (): void {
    myEncender();

    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'malteada sula piña',
            'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
            'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
            'descripcion'      => 'de 250 ml',
        ]);

    $clave = array_key_first($pantalla->get('data.matriz'));

    $pantalla->set("data.matriz.{$clave}.precio_venta", '25.00')
        ->set('data.codigo_producto', 'sci150')
        ->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->firstOrFail();

    // UTF-8: «piña» queda «PIÑA», no «PIñA».
    expect($producto->nombre)->toBe('MALTEADA SULA PIÑA')
        ->and($producto->descripcion)->toBe('DE 250 ML')
        // El enlace del catálogo sigue en minúsculas: es una URL.
        ->and($producto->slug)->toBe('malteada-sula-pina')
        ->and(CodigoBarra::query()->value('codigo'))->toBe('sci150');
});

it('los sabores escritos en minúscula quedan en mayúscula, en la etiqueta y en la tabla', function (): void {
    myEncender();

    $sabor = Atributo::query()->where('valores_libres', true)->firstOrFail();

    $pantalla = Livewire::test(CreateProducto::class)
        ->fillForm([
            'nombre'           => 'Malteada',
            'tipo_producto_id' => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
            'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
        ])
        ->set("data.libres.{$sabor->id}", ['vainilla', 'fresa']);

    expect($pantalla->get("data.libres.{$sabor->id}"))->toBe(['VAINILLA', 'FRESA'])
        ->and(array_column((array) $pantalla->get('data.matriz'), 'nombre'))->toBe(['VAINILLA · Unidad', 'FRESA · Unidad'])
        ->and(AtributoValor::query()->where('atributo_id', $sabor->id)->pluck('valor')->all())->toBe(['VAINILLA', 'FRESA']);
});

it('clientes, proveedores, marcas y categorías también; apagado, todo queda como se escribe', function (): void {
    $antes = Cliente::create(['nombre' => 'María López', 'activo' => true]);

    myEncender();

    expect(Cliente::create(['nombre' => 'José Pérez', 'activo' => true])->nombre)->toBe('JOSÉ PÉREZ')
        ->and(Proveedor::delNombre('Distribuidora del Norte')->nombre)->toBe('DISTRIBUIDORA DEL NORTE')
        ->and(Marca::create(['nombre' => 'Sula', 'slug' => 'sula', 'activa' => true])->nombre)->toBe('SULA')
        // Lo que ya estaba no cambia solo: para eso es pos:mayusculas.
        ->and($antes->refresh()->nombre)->toBe('María López');

    laTienda()->update(['mayusculas' => false]);

    expect(Cliente::create(['nombre' => 'Ana Ruiz', 'activo' => true])->nombre)->toBe('Ana Ruiz')
        ->and(Mayusculas::aplicar('consumidor final'))->toBe('consumidor final');
});

it('volver a sembrar el perfil con la tienda en mayúsculas no duplica las presentaciones', function (): void {
    myEncender();
    $antes = AtributoValor::query()->count();

    $this->seed(PerfilAbarroteriaSeeder::class);

    expect(AtributoValor::query()->count())->toBe($antes);
});

it('pos:mayusculas pasa lo ya cargado y deja los códigos, el SKU y el enlace como estaban', function (): void {
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'leche')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'Leche Sula entera',
        'slug'             => 'leche-sula-entera',
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => 'LECHE-sula-1',
        'clave_atributos'     => '',
        'nombre_variante'     => 'Bolsa',
        'precio_venta'        => '32.00',
        'costo'               => '0',
        'tasa_isv'            => '0.0000',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => 'abc123x', 'es_principal' => true]);
    $cliente = Cliente::create(['nombre' => 'Doña Rosa', 'activo' => true]);

    $this->artisan('pos:mayusculas', ['--force' => true])->assertSuccessful();

    expect($producto->refresh()->nombre)->toBe('LECHE SULA ENTERA')
        ->and($producto->slug)->toBe('leche-sula-entera')
        ->and($variante->refresh()->nombre_variante)->toBe('BOLSA')
        ->and($variante->sku)->toBe('LECHE-sula-1')
        ->and(CodigoBarra::query()->value('codigo'))->toBe('abc123x')
        ->and($cliente->refresh()->nombre)->toBe('DOÑA ROSA')
        ->and(Categoria::where('slug', 'leche')->value('nombre'))->toBe('LECHE')
        ->and(AtributoValor::query()->where('valor', 'UNIDAD')->exists())->toBeTrue()
        // Y lo nuevo, de aquí en adelante, también.
        ->and(Mayusculas::activas())->toBeTrue();

    // Correrlo otra vez no cambia nada.
    $this->artisan('pos:mayusculas', ['--force' => true])->assertSuccessful();
    expect($producto->refresh()->nombre)->toBe('LECHE SULA ENTERA');
});
