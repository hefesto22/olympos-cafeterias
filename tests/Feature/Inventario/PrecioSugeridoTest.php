<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Filament\Resources\Categorias\Pages\ManageCategorias;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Models\Categoria;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
|--------------------------------------------------------------------------
| PRECIO SUGERIDO POR LA GANANCIA SOBRE EL COSTO (3-dic-2026)
|--------------------------------------------------------------------------
| "Ingresar el costo de compra y calcular automáticamente el precio de
| venta". Sugerido y aplicado con un clic: el precio nunca cambia solo a
| espaldas de la etiqueta del estante.
|
|   costo L 40 · ganancia 20 % → L 48 sin ISV → × 1.15 = L 55.20 → L 55.50
*/

function categoriaConGanancia(?string $ganancia): Categoria
{
    $categoria = Categoria::where('slug', 'gaseosas')->firstOrFail();
    $categoria->update(['ganancia' => $ganancia]);

    return $categoria;
}

/**
 * Un producto que ya entró al costo dado, con su precio de hoy.
 */
function comprado(string $costo, string $precio = '50.00', string $tasa = '0.1500', ?string $gananciaPropia = null): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'Aceite '.Str::random(4),
        'slug'             => 'aceite-'.Str::lower(Str::random(6)),
        'activo'           => true,
        'ganancia'         => $gananciaPropia,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => $tasa,
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: [new LineaDeEntrada($variante->id, '12', $costo)],
    );

    return $variante->refresh();
}

function existenciaSugerida(Variante $variante): Existencia
{
    return Existencia::query()->with('variante.producto.categoria')->where('variante_id', $variante->id)->sole();
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('GOLDEN · costo L 40 con 20 % de ganancia y 15 % de ISV sugiere L 55.50', function (): void {
    categoriaConGanancia('20');
    $aceite = comprado('40.00');

    expect(app(PrecioSugeridoService::class)->sugerido($aceite, '40.00'))->toBe('55.50');
});

it('sin ISV (canasta básica exenta) no le suma impuesto', function (): void {
    categoriaConGanancia('20');
    $frijol = comprado('40.00', tasa: '0.0000');

    expect(app(PrecioSugeridoService::class)->sugerido($frijol, '40.00'))->toBe('48.00');
});

it('la ganancia del producto manda sobre la de la categoría', function (): void {
    categoriaConGanancia('20');
    $azucar = comprado('40.00', gananciaPropia: '30');

    // 40 × 1.30 = 52 → × 1.15 = 59.80 → 60.00
    expect(app(PrecioSugeridoService::class)->sugerido($azucar, '40.00'))->toBe('60.00');
});

it('sin ganancia configurada o sin costo no inventa un precio', function (): void {
    categoriaConGanancia(null);
    $aceite = comprado('40.00');

    expect(app(PrecioSugeridoService::class)->sugerido($aceite, '40.00'))->toBeNull();

    categoriaConGanancia('20');

    expect(app(PrecioSugeridoService::class)->sugerido($aceite->refresh(), '0'))->toBeNull();
});

it('redondea hacia arriba a L 0.50, nunca hacia abajo', function (string $valor, string $esperado): void {
    expect(PrecioSugeridoService::redondearHaciaArriba($valor, '0.50'))->toBe($esperado);
})->with([
    'ya redondo'     => ['55.50', '55.50'],
    'sube a .50'     => ['55.20', '55.50'],
    'sube al entero' => ['55.51', '56.00'],
    'un centavo'     => ['0.01', '0.50'],
    'entero exacto'  => ['48.00', '48.00'],
]);

it('Existencias muestra el sugerido junto al precio de hoy', function (): void {
    categoriaConGanancia('20');
    comprado('40.00', precio: '50.00');

    Livewire::test(ListExistencias::class)
        ->assertSee('sugerido L 55.50');
});

it('el filtro deja lo que quedó debajo del sugerido', function (): void {
    categoriaConGanancia('20');
    $barato = comprado('40.00', precio: '50.00');     // sugerido 55.50
    $bien = comprado('40.00', precio: '58.00');

    Livewire::test(ListExistencias::class)
        ->filterTable('debajo_del_sugerido')
        ->assertCanSeeTableRecords([existenciaSugerida($barato)])
        ->assertCanNotSeeTableRecords([existenciaSugerida($bien)]);
});

it('aplica el sugerido con un clic y deja el cambio en la bitácora (§13.2)', function (): void {
    categoriaConGanancia('20');
    $aceite = comprado('40.00', precio: '50.00');

    Livewire::test(ListExistencias::class)
        ->callTableAction('aplicar_sugerido', existenciaSugerida($aceite))
        ->assertHasNoTableActionErrors();

    expect((string) $aceite->refresh()->precio_venta)->toBe('55.50');

    $bitacora = DB::table('activity_log')
        ->where('subject_type', $aceite->getMorphClass())
        ->where('subject_id', $aceite->id)
        ->where('log_name', 'precios')
        ->sole();

    expect(json_decode((string) $bitacora->attribute_changes, true))->toBe([
        'attributes' => ['precio_venta' => '55.50'],
        'old'        => ['precio_venta' => '50.00'],
    ])->and($bitacora->causer_id)->toBe(auth()->id());
});

it('aplica a varios de un jalón y deja quieto lo que no tiene ganancia', function (): void {
    categoriaConGanancia(null);
    $sinGanancia = comprado('40.00', precio: '50.00');
    $conPropia = comprado('40.00', precio: '50.00', gananciaPropia: '20');
    $otroConPropia = comprado('30.00', precio: '20.00', gananciaPropia: '20');   // 30 × 1.2 × 1.15 = 41.40 → 41.50

    Livewire::test(ListExistencias::class)
        ->callTableBulkAction('aplicar_sugerido', [
            existenciaSugerida($sinGanancia),
            existenciaSugerida($conPropia),
            existenciaSugerida($otroConPropia),
        ]);

    expect((string) $sinGanancia->refresh()->precio_venta)->toBe('50.00')
        ->and((string) $conPropia->refresh()->precio_venta)->toBe('55.50')
        ->and((string) $otroConPropia->refresh()->precio_venta)->toBe('41.50');
});

it('sin sugerencia distinta, no ofrece el botón', function (): void {
    categoriaConGanancia('20');
    $yaBien = comprado('40.00', precio: '55.50');

    Livewire::test(ListExistencias::class)
        ->assertTableActionHidden('aplicar_sugerido', existenciaSugerida($yaBien));
});

it('quien solo mira el estante no cambia precios', function (): void {
    categoriaConGanancia('20');
    $aceite = comprado('40.00', precio: '50.00');

    $mira = User::factory()->create();
    $mira->givePermissionTo(Permission::findOrCreate('ViewAny:Existencia', 'web'));
    $this->actingAs($mira);

    Livewire::test(ListExistencias::class)
        ->assertTableActionHidden('aplicar_sugerido', existenciaSugerida($aceite))
        ->assertTableBulkActionHidden('aplicar_sugerido');
});

it('la entrada avisa el precio sugerido mientras se registra', function (): void {
    categoriaConGanancia('20');
    $aceite = comprado('40.00', precio: '50.00');

    $pantalla = Livewire::test(CreateEntrada::class)->call('agregarVariante', $aceite->id);
    $clave = array_key_first($pantalla->get('data.lineas'));

    $pantalla->set("data.lineas.{$clave}.costo_unitario", '44.00')
        ->assertSee('precio sugerido L 61.00');
});

it('la ganancia se fija en la categoría', function (): void {
    $categoria = categoriaConGanancia(null);

    Livewire::test(ManageCategorias::class)
        ->callTableAction('edit', $categoria, ['ganancia' => '25'])
        ->assertHasNoTableActionErrors();

    expect((string) $categoria->refresh()->ganancia)->toBe('25.00');
});
