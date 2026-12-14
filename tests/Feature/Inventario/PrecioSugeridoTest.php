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
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;

/*
|--------------------------------------------------------------------------
| PRECIO SUGERIDO POR LA GANANCIA SOBRE EL COSTO (3-dic-2026)
|--------------------------------------------------------------------------
| "Ingresar el costo de compra y calcular automáticamente el precio de
| venta". Sugerido y aplicado con un clic: el precio nunca cambia solo a
| espaldas de la etiqueta del estante.
|
|   costo L 40 · ganancia 20 % → L 48 sin ISV → × 1.15 = L 55.20 → L 55.00
|
| 6-dic-2026: el súper cierra el precio calculado al lempira más cercano (.50
| sube, .49 baja); la cafetería, hacia arriba a L 0.50.
|
| 5-dic-2026: la ganancia es del PRODUCTO y de cada presentación, ya no de la
| categoría.
*/

/**
 * Un producto que ya entró al costo dado, con su precio de hoy. La ganancia
 * es la general del producto.
 */
function comprado(string $costo, string $precio = '50.00', string $tasa = '0.1500', ?string $gananciaPropia = '20'): Variante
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
    // Estos números son del kardex con el costo tal como se escribe. El costo
    // con ISV (10-dic-2026) tiene su archivo: DescuentoFleteYTotalTest.
    config(['pos.negocios.abarroteria.costo_con_isv' => false]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('GOLDEN · costo L 40 con 20 % de ganancia y 15 % de ISV sugiere L 55.00 en el súper', function (): void {
    $aceite = comprado('40.00');

    // 40 × 1.20 = 48.00 · × 1.15 = 55.20 · al lempira más cercano = 55.00.
    expect(app(PrecioSugeridoService::class)->sugerido($aceite, '40.00'))->toBe('55.00');
});

it('GOLDEN · la misma cuenta en la cafetería sube a L 55.50', function (): void {
    $aceite = comprado('40.00');
    config(['pos.negocio' => 'cafeteria']);

    expect(app(PrecioSugeridoService::class)->sugerido($aceite, '40.00'))->toBe('55.50');
});

it('al lempira más cercano: .50 o más sube, .49 o menos baja (6-dic-2026)', function (string $valor, string $esperado): void {
    expect(PrecioSugeridoService::redondearAlMasCercano($valor, '1.00'))->toBe($esperado);
})->with([
    'sube con .50'    => ['138.50', '139.00'],
    'baja con .49'    => ['138.49', '138.00'],
    'sube con .51'    => ['55.51', '56.00'],
    'baja con .20'    => ['55.20', '55.00'],
    'entero exacto'   => ['48.00', '48.00'],
    'de 12 decimales' => ['138.499999999999', '138.00'],
]);

it('el precio que calcula el súper nunca queda en cero', function (): void {
    // L 0.40 cerrado al lempira daría 0.00: cero es «solo se compra».
    expect(PrecioSugeridoService::cerrar('0.40'))->toBe('1.00')
        ->and(PrecioSugeridoService::cerrar('0'))->toBe('0.00')
        ->and(PrecioSugeridoService::precioPara('0.30', '10', '0.15'))->toBe('1.00');
});

it('sin ISV (canasta básica exenta) no le suma impuesto', function (): void {
    $frijol = comprado('40.00', tasa: '0.0000');

    expect(app(PrecioSugeridoService::class)->sugerido($frijol, '40.00'))->toBe('48.00');
});

it('la ganancia de la presentación manda sobre la del producto (5-dic-2026)', function (): void {
    $libra = comprado('40.00', tasa: '0.0000');
    $quintal = presentacionConGanancia($libra, 'Quintal', '100', precio: '4500.00', ganancia: '15');
    $arroba = presentacionConGanancia($libra, 'Arroba', '25', precio: '1100.00');

    $servicio = app(PrecioSugeridoService::class);

    // Libra: 40 × 1.20 = 48. Quintal: 4,000 × 1.15 = 4,600. Arroba, sin la
    // suya, con la del producto: 1,000 × 1.20 = 1,200.
    expect($servicio->sugerido($libra, '40.00'))->toBe('48.00')
        ->and($servicio->sugerido($quintal, '40.00'))->toBe('4600.00')
        ->and($servicio->sugerido($arroba, '40.00'))->toBe('1200.00');
});

it('sin ganancia configurada o sin costo no inventa un precio', function (): void {
    $aceite = comprado('40.00', gananciaPropia: null);

    expect(app(PrecioSugeridoService::class)->sugerido($aceite, '40.00'))->toBeNull();

    $aceite->producto->update(['ganancia' => '20']);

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
    comprado('40.00', precio: '50.00');

    Livewire::test(ListExistencias::class)
        ->assertSee('sugerido L 55.00');
});

it('el filtro deja lo que quedó debajo del sugerido', function (): void {
    $barato = comprado('40.00', precio: '50.00');     // sugerido 55.00
    $bien = comprado('40.00', precio: '58.00');

    Livewire::test(ListExistencias::class)
        ->filterTable('debajo_del_sugerido')
        ->assertCanSeeTableRecords([existenciaSugerida($barato)])
        ->assertCanNotSeeTableRecords([existenciaSugerida($bien)]);
});

it('aplica el sugerido a los marcados y deja el cambio en la bitácora (§13.2)', function (): void {
    $aceite = comprado('40.00', precio: '50.00');

    Livewire::test(ListExistencias::class)
        ->callTableBulkAction('aplicar_sugerido', [existenciaSugerida($aceite)]);

    expect((string) $aceite->refresh()->precio_venta)->toBe('55.00');

    $bitacora = DB::table('activity_log')
        ->where('subject_type', $aceite->getMorphClass())
        ->where('subject_id', $aceite->id)
        ->where('log_name', 'precios')
        ->sole();

    expect(json_decode((string) $bitacora->attribute_changes, true))->toBe([
        'attributes' => ['precio_venta' => '55.00'],
        'old'        => ['precio_venta' => '50.00'],
    ])->and($bitacora->causer_id)->toBe(auth()->id());
});

it('aplica a varios de un jalón y deja quieto lo que no tiene ganancia', function (): void {
    $sinGanancia = comprado('40.00', precio: '50.00', gananciaPropia: null);
    $conPropia = comprado('40.00', precio: '50.00', gananciaPropia: '20');
    $otroConPropia = comprado('30.00', precio: '20.00', gananciaPropia: '20');   // 30 × 1.2 × 1.15 = 41.40 → 41.00

    Livewire::test(ListExistencias::class)
        ->callTableBulkAction('aplicar_sugerido', [
            existenciaSugerida($sinGanancia),
            existenciaSugerida($conPropia),
            existenciaSugerida($otroConPropia),
        ]);

    expect((string) $sinGanancia->refresh()->precio_venta)->toBe('50.00')
        ->and((string) $conPropia->refresh()->precio_venta)->toBe('55.00')
        ->and((string) $otroConPropia->refresh()->precio_venta)->toBe('41.00');
});

it('«Actualizar» en Existencias es la misma tabla de precios que en Productos (14-dic-2026)', function (): void {
    $aceite = comprado('40.00', precio: '50.00');

    Livewire::test(ListExistencias::class)
        ->assertTableActionVisible('actualizarPrecios', existenciaSugerida($aceite))
        ->callTableAction('actualizarPrecios', existenciaSugerida($aceite), data: [
            'ganancia' => [$aceite->id => null],
            'precio'   => [$aceite->id => '57.00'],
        ])
        ->assertHasNoTableActionErrors();

    expect((string) $aceite->refresh()->precio_venta)->toBe('57.00')
        ->and($aceite->ganancia)->toBeNull()
        ->and(data_get(Activity::query()->where('log_name', 'precios')->where('subject_id', $aceite->id)->latest('id')->firstOrFail()->properties, 'motivo'))->toBe('Precio cambiado desde Existencias');
});

it('quien solo mira el estante no cambia precios', function (): void {
    $aceite = comprado('40.00', precio: '50.00');

    $mira = User::factory()->create();
    $mira->givePermissionTo(Permission::findOrCreate('ViewAny:Existencia', 'web'));
    $this->actingAs($mira);

    Livewire::test(ListExistencias::class)
        ->assertTableActionHidden('actualizarPrecios', existenciaSugerida($aceite))
        ->assertTableBulkActionHidden('aplicar_sugerido');
});

it('al registrar, lo que tiene ganancia % actualiza su precio solo, y queda en la bitácora', function (): void {
    $aceite = comprado('40.00', precio: '50.00');

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [['variante_id' => $aceite->id, 'cantidad' => '12', 'costo_unitario' => '60.00']],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((string) $aceite->refresh()->precio_venta)->toBe('69.00')
        ->and(Activity::query()->where('log_name', 'precios')->count())->toBe(1);
});

it('sin ganancia % el precio no se toca: se cambia a mano', function (): void {
    $aceite = comprado('40.00', precio: '50.00', gananciaPropia: null);

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [['variante_id' => $aceite->id, 'cantidad' => '12', 'costo_unitario' => '60.00']],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((string) $aceite->refresh()->precio_venta)->toBe('50.00');
});

it('al registrar también ponen su precio la arroba y el quintal, cada uno con su ganancia', function (): void {
    $libra = comprado('40.00', precio: '45.00', tasa: '0.0000');
    $quintal = presentacionConGanancia($libra, 'Quintal', '100', precio: '4500.00', ganancia: '15');
    $soloCompra = presentacionConGanancia($libra, 'Saco', '50', precio: '0');

    // 12 a L 40 + 12 a L 60 = L 50 la libra → libra 60.00, quintal 5,750.00.
    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [['variante_id' => $libra->id, 'cantidad' => '12', 'costo_unitario' => '60.00']],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect((string) $libra->refresh()->precio_venta)->toBe('60.00')
        ->and((string) $quintal->refresh()->precio_venta)->toBe('5750.00')
        // El saco solo se compra (precio cero): no se le inventa un precio.
        ->and((string) $soloCompra->refresh()->precio_venta)->toBe('0.00')
        ->and(Activity::query()->where('log_name', 'precios')->count())->toBe(2);
});

it('Existencias propone también el de las presentaciones, y deja quieta la que solo se compra', function (): void {
    $libra = comprado('40.00', precio: '45.00', tasa: '0.0000');
    $quintal = presentacionConGanancia($libra, 'Quintal', '100', precio: '4500.00', ganancia: '15');
    presentacionConGanancia($libra, 'Saco', '50', precio: '0');

    $propuestas = app(PrecioSugeridoService::class)->propuestas(existenciaSugerida($libra));

    expect(array_map(fn (array $p): array => [$p['variante']->id, $p['antes'], $p['precio']], $propuestas))->toBe([
        [$libra->id, '45.00', '48.00'],
        [$quintal->id, '4500.00', '4600.00'],
    ]);

    // Con la base ya en su precio, el quintal todavía tiene propuesta.
    $libra->update(['precio_venta' => '48.00']);

    expect(app(PrecioSugeridoService::class)->propuestas(existenciaSugerida($libra->refresh())))->toHaveCount(1);
});

it('la categoría ya no tiene ganancia: es del producto (5-dic-2026)', function (): void {
    expect(Schema::hasColumn('categorias', 'ganancia'))->toBeFalse()
        ->and(Schema::hasColumn('variantes', 'ganancia'))->toBeTrue();

    Livewire::test(ManageCategorias::class)
        ->mountTableAction('edit', Categoria::where('slug', 'gaseosas')->firstOrFail())
        ->assertDontSee('Ganancia sobre el costo');
});

it('la base no acepta una ganancia negativa en la presentación', function (): void {
    $libra = comprado('40.00');

    expect(fn () => DB::table('variantes')->where('id', $libra->id)->update(['ganancia' => -1]))
        ->toThrow(QueryException::class);
});

/**
 * Un empaque de la variante dada: la arroba, el quintal, la caja.
 */
function presentacionConGanancia(Variante $base, string $nombre, string $factor, string $precio, ?string $ganancia = null): Variante
{
    return Variante::create([
        'producto_id'         => $base->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => Str::lower($nombre).'-'.Str::lower(Str::random(4)),
        'nombre_variante'     => $nombre,
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => $base->tasa_isv,
        'controla_existencia' => true,
        'activo'              => true,
        'variante_base_id'    => $base->id,
        'factor_base'         => $factor,
        'ganancia'            => $ganancia,
    ]);
}
