<?php

declare(strict_types=1);

use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| EL PRODUCTO NUEVO SIN SALIR DE LA ENTRADA (11-dic-2026)
|--------------------------------------------------------------------------
| Mauricio: "¿no crees que es demasiado trabajo registrar todo uno por uno?".
| Escanear un código que no existe abre «Producto nuevo»: con lo básico se
| crea y la línea entra.
|
| GOLDEN, a mano (costo con ISV, ganancia 20 %, ISV 15 %, cierre al lempira):
|
|   GALLETA MARÍA 200 G, caja de 24, 5 cajas a L 138.00 cada una
|   costo de la unidad  138.00 ÷ 24 = 5.75 con ISV → 5.75 ÷ 1.15 = 5.0000
|   precio de la unidad 5.0000 × 1.20 × 1.15 = 6.90        → L 7.00
|   precio de la caja   5.0000 × 24 × 1.20 × 1.15 = 165.60 → L 166.00
|   la línea            5 cajas × L 138.00 = L 690.00
|   al registrar        120 unidades, promedio L 5.0000, el precio no cambia
*/

const PN_CAJA = '7421000198765';
const PN_UNIDAD = '7421000198772';

function pnCategoria(): int
{
    return (int) Categoria::where('slug', 'galletas')->firstOrFail()->id;
}

/**
 * @return Testable<CreateEntrada>
 */
function pnEntrada(): Testable
{
    return Livewire::test(CreateEntrada::class);
}

/**
 * @param Testable<CreateEntrada> $pantalla
 *
 * @return list<array<string, mixed>>
 */
function pnLineas(Testable $pantalla): array
{
    /** @var array<string, array<string, mixed>> $lineas */
    $lineas = $pantalla->get('data.lineas') ?? [];

    return array_values($lineas);
}

/**
 * Lo que manda el recuadro para la galleta del golden; se cambia lo que el
 * test necesite.
 *
 * @param array<string, mixed> $cambios
 *
 * @return array<string, mixed>
 */
function pnGalleta(array $cambios = []): array
{
    return [
        'codigo'         => PN_CAJA,
        'nombre'         => 'Galleta María 200 g',
        'categoria'      => (string) pnCategoria(),
        'forma'          => 'Unidad',
        'tasa'           => '0.1500',
        'de_empaque'     => true,
        'empaque'        => 'Caja',
        'trae'           => '24',
        'codigo_unidad'  => '',
        'llegaron'       => '5',
        'costo'          => '138.00',
        'ganancia'       => '20',
        'precio'         => '',
        'precio_empaque' => '',
        ...$cambios,
    ];
}

function pnExistente(string $nombre, string $codigo): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => pnCategoria(),
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => '45.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);

    return $variante;
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    // Como en el súper: los nombres se guardan en mayúsculas.
    laTienda()->update(['mayusculas' => true]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('el código que no existe abre «Producto nuevo» con lo que hace falta para llenarlo', function (): void {
    $respuesta = [];
    $pantalla = pnEntrada()->call('agregarPorTexto', '3*'.PN_CAJA)
        ->assertReturned(function (array $r) use (&$respuesta): bool {
            $respuesta = $r;

            return true;
        });

    $nuevo = $respuesta['nuevo'];

    expect($respuesta['estado'])->toBe('nuevo')
        ->and($nuevo['codigo'])->toBe(PN_CAJA)
        ->and($nuevo['cantidad'])->toBe('3')
        ->and($nuevo['de_empaque'])->toBeFalse()
        ->and($nuevo['tasa'])->toBe('0.1500')
        ->and(array_column($nuevo['tasas'], 'etiqueta'))->toBe(['15 %', '18 %', 'Exento'])
        ->and(array_column($nuevo['formas'], 'nombre'))->toBe(['Unidad', 'Libra'])
        ->and($nuevo['formas'][0]['empaques'])->toContain('Caja', 'Fardo', 'Six pack')
        ->and($nuevo['formas'][0]['empaques'])->not->toContain('Unidad')
        ->and($nuevo['formas'][1]['empaques'])->toBe(['Arroba', 'Quintal'])
        ->and($nuevo['formas'][1]['decimales'])->toBeTrue()
        ->and(array_column($nuevo['categorias'], 'nombre'))->toContain('Panadería y snacks › Galletas')
        ->and(pnLineas($pantalla))->toBe([]);
});

it('un código de 14 dígitos llega marcado como de empaque: es el de la caja', function (): void {
    pnEntrada()
        ->call('agregarPorTexto', '17421000198762')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'nuevo' && $r['nuevo']['de_empaque'] === true);
});

it('los precios se calculan en el servidor: costo de la unidad, sugerido y sin cerrar (golden)', function (): void {
    pnEntrada()
        ->call('preciosDelNuevo', '138.00', '20', '0.1500', '24', true)
        ->assertReturned(fn (array $r): bool => $r === [
            'unidad'         => 'L 5.75',
            'precio'         => '7.00',
            'empaque'        => '166.00',
            'precio_exacto'  => '6.90',
            'empaque_exacto' => '165.60',
            'avisos'         => [],
        ]);
});

it('34.50 cierra en 35.00: el medio lempira sube, sin errores de punto flotante', function (): void {
    pnEntrada()
        ->call('preciosDelNuevo', '28.75', '20', '0.1500', '', false)
        ->assertReturned(fn (array $r): bool => $r['precio'] === '35.00' && $r['precio_exacto'] === '34.50' && $r['unidad'] === null);
});

it('crear y agregar: el producto queda con su unidad y su caja, y la línea entra con las cajas (golden)', function (): void {
    $pantalla = pnEntrada()
        ->call('agregarPorTexto', PN_CAJA)
        ->call('crearNuevo', pnGalleta(['codigo_unidad' => PN_UNIDAD]))
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado' && str_contains($r['mensaje'], 'Producto nuevo'));

    $producto = Producto::query()->where('nombre', 'GALLETA MARÍA 200 G')->firstOrFail();
    $unidad = Variante::query()->where('producto_id', $producto->id)->whereNull('variante_base_id')->firstOrFail();
    $caja = Variante::query()->where('producto_id', $producto->id)->whereNotNull('variante_base_id')->firstOrFail();

    expect($producto->tipoProducto->slug)->toBe('abarrote')
        ->and($producto->categoria_id)->toBe(pnCategoria())
        ->and($producto->ganancia)->toBe('20.00')
        ->and($unidad->nombre_variante)->toBe('Unidad')
        ->and($unidad->precio_venta)->toBe('7.00')
        ->and($unidad->costo)->toBe('5.0000')
        ->and($unidad->tasa_isv)->toBe('0.1500')
        ->and($caja->nombre_variante)->toBe('Caja')
        ->and($caja->variante_base_id)->toBe($unidad->id)
        ->and($caja->factor_base)->toBe('24.000')
        ->and($caja->precio_venta)->toBe('166.00')
        ->and(CodigoBarra::where('codigo', PN_CAJA)->value('variante_id'))->toBe($caja->id)
        ->and(CodigoBarra::where('codigo', PN_UNIDAD)->value('variante_id'))->toBe($unidad->id);

    $lineas = pnLineas($pantalla);

    expect($lineas)->toHaveCount(1)
        ->and($lineas[0]['variante_id'])->toBe($caja->id)
        ->and($lineas[0]['cantidad'])->toBe('5')
        ->and($lineas[0]['costo_unitario'])->toBe('138.00');

    // Al registrar: 120 unidades al promedio de L 5.0000; el precio ya era el sugerido.
    $pantalla->set('data.fecha_operacion', Carbon::today()->toDateString())
        ->call('create')
        ->assertHasNoErrors();

    $existencia = Existencia::query()->where('variante_id', $unidad->id)->firstOrFail();

    expect($existencia->cantidad)->toBe('120.000')
        ->and($existencia->costo_promedio)->toBe('5.0000')
        ->and($unidad->refresh()->precio_venta)->toBe('7.00')
        ->and($caja->refresh()->precio_venta)->toBe('166.00');

    // El mismo código ya no es nuevo: suma a la línea de la próxima entrada.
    pnEntrada()
        ->call('agregarPorTexto', PN_CAJA)
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');
});

it('por libra y con el código de la libra: el azúcar exento, 50.5 lb a L 14.00', function (): void {
    $pantalla = pnEntrada()
        ->call('crearNuevo', pnGalleta([
            'nombre'     => 'Azúcar blanca',
            'categoria'  => (string) Categoria::where('slug', 'azucar-y-sal')->value('id'),
            'forma'      => 'Libra',
            'tasa'       => '0',
            'de_empaque' => false,
            'llegaron'   => '50.5',
            'costo'      => '14',
            'ganancia'   => '15',
        ]))
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    $libra = Variante::query()->whereHas('producto', fn ($q) => $q->where('nombre', 'AZÚCAR BLANCA'))->firstOrFail();

    // 14.00 exento × 1.15 de ganancia = 16.10 → L 16.00.
    expect($libra->producto->tipoProducto->slug)->toBe('granel')
        ->and($libra->producto->unidad->nombre)->toBe('Libra')
        ->and($libra->nombre_variante)->toBe('Libra')
        ->and($libra->precio_venta)->toBe('16.00')
        ->and($libra->costo)->toBe('14.0000')
        ->and($libra->tasa_isv)->toBe('0.0000')
        ->and(CodigoBarra::where('codigo', PN_CAJA)->value('variante_id'))->toBe($libra->id)
        ->and(pnLineas($pantalla)[0]['cantidad'])->toBe('50.5');
});

it('sin ganancia el precio queda como se escribió, y el producto sin ganancia', function (): void {
    pnEntrada()
        ->call('crearNuevo', pnGalleta(['ganancia' => '', 'precio' => '7.50', 'precio_empaque' => '170']))
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    $producto = Producto::query()->where('nombre', 'GALLETA MARÍA 200 G')->firstOrFail();

    expect($producto->ganancia)->toBeNull()
        ->and($producto->variantes()->whereNull('variante_base_id')->value('precio_venta'))->toBe('7.50')
        ->and($producto->variantes()->whereNotNull('variante_base_id')->value('precio_venta'))->toBe('170.00');
});

it('con ganancia manda el servidor: un precio escrito distinto no se cuela', function (): void {
    pnEntrada()
        ->call('crearNuevo', pnGalleta(['precio' => '1.00', 'precio_empaque' => '1.00']))
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    expect(Variante::query()->whereHas('producto', fn ($q) => $q->where('nombre', 'GALLETA MARÍA 200 G'))->whereNull('variante_base_id')->value('precio_venta'))->toBe('7.00');
});

it('lo que falta lo dice en el recuadro y no crea nada', function (array $cambios, string $mensaje): void {
    $pantalla = pnEntrada()
        ->call('crearNuevo', pnGalleta($cambios))
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], $mensaje));

    expect(Producto::query()->count())->toBe(0)
        ->and(pnLineas($pantalla))->toBe([]);
})->with([
    'sin nombre'      => [['nombre' => '  '], 'Falta el nombre'],
    'sin categoría'   => [['categoria' => ''], 'Elegí la categoría'],
    'caja sin trae'   => [['trae' => ''], 'cuántas trae'],
    'trae una'        => [['trae' => '1'], 'más de una'],
    'sin costo'       => [['costo' => ''], 'Escribí el costo'],
    'media caja'      => [['llegaron' => '2.5'], 'enteros'],
    'ISV inventado'   => [['tasa' => '0.07'], 'Elegí el ISV'],
    'sin precio'      => [['ganancia' => '', 'precio' => ''], 'Falta el precio'],
    'precio de caja'  => [['ganancia' => '', 'precio' => '7', 'precio_empaque' => ''], 'Falta el precio de Caja'],
    'empaque de otro' => [['empaque' => 'Quintal'], 'no es una presentación de Unidad'],
]);

it('un nombre que ya existe no se repite', function (): void {
    pnExistente('GALLETA MARÍA 200 G', '7421000100001');

    pnEntrada()
        ->call('crearNuevo', pnGalleta())
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'Ya hay un producto que se llama'));

    expect(Producto::query()->count())->toBe(1);
});

it('el código de la unidad que ya es de otro producto lo rechaza diciendo de cuál, sin dejar nada a medias', function (): void {
    pnExistente('CAFÉ MOLIDO 400 G', PN_UNIDAD);

    pnEntrada()
        ->call('crearNuevo', pnGalleta(['codigo_unidad' => PN_UNIDAD]))
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'CAFÉ MOLIDO 400 G'));

    expect(Producto::query()->count())->toBe(1)
        ->and(CodigoBarra::where('codigo', PN_CAJA)->exists())->toBeFalse();
});

it('«ya lo tengo con otro código»: se lo suma al que existe y la línea entra', function (): void {
    $welches = pnExistente('WELCHES UVA 1 L', '0041800300011');

    $pantalla = pnEntrada()
        ->call('asignarCodigo', $welches->id, '0041800300028', '2')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado' && str_contains($r['mensaje'], 'ahora también es de'));

    $nuevo = CodigoBarra::where('codigo', '0041800300028')->firstOrFail();

    expect($nuevo->variante_id)->toBe($welches->id)
        ->and($nuevo->es_principal)->toBeFalse()
        ->and(CodigoBarra::where('codigo', '0041800300011')->value('es_principal'))->toBeTrue()
        ->and(pnLineas($pantalla)[0]['variante_id'])->toBe($welches->id)
        ->and(pnLineas($pantalla)[0]['cantidad'])->toBe('2');

    // Ya no pregunta: suma.
    $pantalla->call('agregarPorTexto', '0041800300028')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    expect(pnLineas($pantalla)[0]['cantidad'])->toBe('3');
});

it('«ya lo tengo» no le quita el código a otro producto', function (): void {
    $welches = pnExistente('WELCHES UVA 1 L', '0041800300011');
    pnExistente('CAFÉ MOLIDO 400 G', PN_UNIDAD);

    pnEntrada()
        ->call('asignarCodigo', $welches->id, PN_UNIDAD, '1')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'CAFÉ MOLIDO 400 G'));

    expect(CodigoBarra::where('codigo', PN_UNIDAD)->value('variante_id'))->not->toBe($welches->id);
});

it('sin permiso para crear productos solo avisa', function (): void {
    foreach (['ViewAny:Entrada', 'View:Entrada', 'Create:Entrada'] as $permiso) {
        Permission::findOrCreate($permiso, 'web');
    }

    $rol = Role::findOrCreate('solo-entradas', 'web');
    $rol->syncPermissions(['ViewAny:Entrada', 'View:Entrada', 'Create:Entrada']);
    $usuario = User::factory()->create();
    $usuario->assignRole($rol);
    $this->actingAs($usuario);

    pnEntrada()
        ->call('agregarPorTexto', PN_CAJA)
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'quien maneja el catálogo'))
        ->call('crearNuevo', pnGalleta())
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'No tenés permiso'));

    expect(Producto::query()->count())->toBe(0);
});

it('un negocio sin alta rápida deja el aviso de siempre', function (): void {
    config(['pos.negocios.abarroteria.alta_rapida' => null]);

    pnEntrada()
        ->call('agregarPorTexto', PN_CAJA)
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'no está registrado'));
});
