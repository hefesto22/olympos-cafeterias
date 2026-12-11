<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Entrada;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Inventario\AnularEntradaService;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| CARGAR LA ENTRADA ESCANEANDO (14-oct-2026)
|--------------------------------------------------------------------------
| "Mejorar el diseño y la funcionalidad." El camión se descarga escaneando
| empaques, como en la caja: cada escaneo agrega la línea o suma uno, el
| costo sale de la última compra, y cada línea avisa si lo que se pagó ya no
| deja margen contra el precio de venta.
*/

function mercaderia(
    string $nombre,
    string $precio,
    string $unidad = 'Unidad',
    ?string $codigo = null,
    bool $inventario = true,
): Variante {
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', $unidad)->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'nombre_variante'     => $unidad === 'Libra' ? 'Libra' : null,
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => $inventario,
        'activo'              => true,
    ]);

    if ($codigo !== null) {
        CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);
    }

    return $variante;
}

function empaqueDe(Variante $base, string $nombre, string $factor, string $precio = '0'): Variante
{
    return Variante::create([
        'producto_id'         => $base->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => Str::slug($nombre),
        'nombre_variante'     => $nombre,
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
        'variante_base_id'    => $base->id,
        'factor_base'         => $factor,
    ]);
}

/**
 * @return Testable<CreateEntrada>
 */
function laEntradaNueva(): Testable
{
    return Livewire::test(CreateEntrada::class);
}

/**
 * Las líneas del formulario, sin las claves UUID del repeater.
 *
 * @param Testable<CreateEntrada> $pantalla
 *
 * @return list<array<string, mixed>>
 */
function lineasDe(Testable $pantalla): array
{
    /** @var array<string, array<string, mixed>> $lineas */
    $lineas = $pantalla->get('data.lineas') ?? [];

    return array_values($lineas);
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('arranca sin líneas vacías: la primera la pone el escáner', function (): void {
    expect(lineasDe(laEntradaNueva()))->toBe([]);
});

it('escanear agrega la línea con cantidad 1', function (): void {
    $aceite = mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    $pantalla = laEntradaNueva()
        ->call('agregarPorTexto', '7421000112233')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    expect(lineasDe($pantalla))->toHaveCount(1)
        ->and(lineasDe($pantalla)[0]['variante_id'])->toBe($aceite->id)
        ->and(lineasDe($pantalla)[0]['cantidad'])->toBe('1');
});

it('escanear dos veces el mismo suma, no duplica la línea', function (): void {
    mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    $pantalla = laEntradaNueva()
        ->call('agregarPorTexto', '7421000112233')
        ->call('agregarPorTexto', '7421000112233')
        ->assertReturned(fn (array $r): bool => str_contains($r['mensaje'], 'ahora son 2'));

    expect(lineasDe($pantalla))->toHaveCount(1)
        ->and(lineasDe($pantalla)[0]['cantidad'])->toBe('2');
});

it('10* antes del código mete diez de una vez, como en la caja', function (): void {
    mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    $pantalla = laEntradaNueva()->call('agregarPorTexto', '10*7421000112233');

    expect(lineasDe($pantalla)[0]['cantidad'])->toBe('10');
});

it('el costo se llena con el de la última compra de esa presentación, sin contar anuladas', function (): void {
    $aceite = mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');
    $registrar = app(RegistrarEntradaService::class);

    $registrar->registrar(laTienda(), elCajero(), Carbon::today()->subDays(2), [new LineaDeEntrada($aceite->id, '12', '50.00')]);
    $anulada = $registrar->registrar(laTienda(), elCajero(), Carbon::today()->subDay(), [new LineaDeEntrada($aceite->id, '12', '99.00')]);
    app(AnularEntradaService::class)->anular($anulada, elCajero(), 'Se cargó con el precio equivocado');

    $pantalla = laEntradaNueva()->call('agregarPorTexto', '7421000112233');

    expect(lineasDe($pantalla)[0]['costo_unitario'])->toBe('50.00');
});

it('la primera compra deja el costo vacío y lo pide', function (): void {
    mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    laEntradaNueva()
        ->call('agregarPorTexto', '7421000112233')
        ->assertReturned(fn (array $r): bool => str_contains($r['mensaje'], 'escribí el costo'));
});

it('un código con letras también se encuentra, igual que en la caja (5-dic-2026)', function (): void {
    // En Cololaca: «sci150» se vendía en caja pero en Entradas daba "Nada coincide".
    $prueba = mercaderia('Prueba ticket', '13.00', codigo: 'sci150');

    $pantalla = laEntradaNueva()
        ->call('agregarPorTexto', 'sci150')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');

    expect(lineasDe($pantalla)[0]['variante_id'])->toBe($prueba->id)
        ->and(EntradaForm::buscar('sci150'))->toHaveKey($prueba->id);
});

it('un código que no existe abre «Producto nuevo» y no agrega nada todavía', function (): void {
    // 11-dic-2026: antes era un error; ahora se crea ahí mismo (ProductoNuevoEnEntradaTest).
    $pantalla = laEntradaNueva()
        ->call('agregarPorTexto', '7421009999990')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'nuevo' && $r['nuevo']['codigo'] === '7421009999990');

    expect(lineasDe($pantalla))->toBe([]);
});

it('por nombre con varias coincidencias deja elegir, y respeta el 3*', function (): void {
    $frijol = mercaderia('Frijol rojo', '18.00', unidad: 'Libra');
    $quintal = empaqueDe($frijol, 'Quintal', '100');
    empaqueDe($frijol, 'Arroba', '25');

    $pantalla = laEntradaNueva()
        ->call('agregarPorTexto', '3*frijol')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'varios'
            && in_array('Frijol rojo · Quintal de 100 libras', array_column($r['opciones'], 'etiqueta'), true));

    expect(lineasDe($pantalla))->toBe([]);

    $pantalla->call('agregarVariante', $quintal->id, '3*frijol');

    expect(lineasDe($pantalla)[0]['variante_id'])->toBe($quintal->id)
        ->and(lineasDe($pantalla)[0]['cantidad'])->toBe('3');
});

it('las palabras se buscan en cualquier orden: «quintal frijol» encuentra el quintal', function (): void {
    $frijol = mercaderia('Frijol rojo', '18.00', unidad: 'Libra');
    $quintal = empaqueDe($frijol, 'Quintal', '100');
    empaqueDe($frijol, 'Arroba', '25');

    $pantalla = laEntradaNueva()->call('agregarPorTexto', 'quintal frijol');

    expect(lineasDe($pantalla)[0]['variante_id'])->toBe($quintal->id);
});

it('no agrega lo que no lleva inventario, y dice por qué', function (): void {
    mercaderia('Recarga Tigo', '50.00', codigo: '7421000445566', inventario: false);

    $pantalla = laEntradaNueva()
        ->call('agregarPorTexto', '7421000445566')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'no lleva inventario'));

    expect(lineasDe($pantalla))->toBe([]);
});

it('no acepta medio aceite, pero sí media libra', function (): void {
    mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');
    mercaderia('Arroz blanco', '16.00', unidad: 'Libra');

    laEntradaNueva()
        ->call('agregarPorTexto', '1.5*7421000112233')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'unidad entera'))
        ->call('agregarPorTexto', '1.5*arroz')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado');
});

it('lo escaneado se registra igual que lo cargado a mano, con la fecha que trae el formulario', function (): void {
    // A media tarde, como en la tienda: la fecha de hoy que trae el selector
    // lleva la hora y no puede chocar con la regla de "no en el futuro".
    $this->travelTo(Carbon::today()->setTime(15, 30));
    $aceite = mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');

    // El camino completo: escanear, escribir el costo y guardar.
    $pantalla = laEntradaNueva()->call('agregarPorTexto', '24*7421000112233');
    $clave = array_key_first($pantalla->get('data.lineas'));

    $pantalla->set("data.lineas.{$clave}.costo_unitario", '50.00')
        ->call('create')
        ->assertHasNoFormErrors();

    $entrada = Entrada::query()->with('lineas')->firstOrFail();

    expect($entrada->total)->toBe('1200.00')
        ->and($entrada->lineas)->toHaveCount(1)
        ->and($entrada->lineas->first()?->variante_id)->toBe($aceite->id);
});

it('el mismo producto en dos líneas a mano no pasa: se suma en una', function (): void {
    $aceite = mercaderia('Aceite Clover 750 ml', '68.00');

    laEntradaNueva()
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [
                ['variante_id' => $aceite->id, 'cantidad' => '1', 'costo_unitario' => '50.00'],
                ['variante_id' => $aceite->id, 'cantidad' => '2', 'costo_unitario' => '50.00'],
            ],
        ])
        ->call('create')
        ->assertHasFormErrors();

    expect(Entrada::query()->count())->toBe(0);
});

it('cada línea dice cuánto hay y a cuánto está el costo, no el precio de venta', function (): void {
    $aceite = mercaderia('Aceite Clover 750 ml', '68.00', codigo: '7421000112233');
    app(RegistrarEntradaService::class)->registrar(laTienda(), elCajero(), Carbon::today(), [new LineaDeEntrada($aceite->id, '24', '50.00')]);

    // 5-dic-2026: la entrada es de compra. El precio de venta, el margen y
    // las pérdidas se ven en Productos y en Existencias.
    laEntradaNueva()
        ->call('agregarPorTexto', '7421000112233')
        ->assertSee('Stock 24 u · Costo prom. L 50.00/u')
        ->assertDontSee('Precio L 68.00')
        ->assertDontSee('margen')
        ->assertDontSee('Nuevo precio');
});

it('dice a cuánto sale cada libra y a cuánto queda el costo PONDERADO (5-dic-2026)', function (): void {
    // 44 libras a L 13 en existencia; entra un quintal a L 1,800 (L 18 la
    // libra). Promedio: (572 + 1,800) ÷ 144 = L 16.4722 la libra.
    $frijol = mercaderia('Frijol rojo', '18.00', unidad: 'Libra');
    $quintal = empaqueDe($frijol, 'Quintal', '100', precio: '1430.00');
    app(RegistrarEntradaService::class)->registrar(laTienda(), elCajero(), Carbon::today(), [new LineaDeEntrada($frijol->id, '44', '13.00')]);

    $pantalla = laEntradaNueva()->call('agregarVariante', $quintal->id);
    $clave = array_key_first($pantalla->get('data.lineas'));

    $pantalla->set("data.lineas.{$clave}.costo_unitario", '1800.00')
        ->assertSee('Stock 44 lb · Costo prom. L 13.00/lb')
        ->assertSee('L 18.00/lb → prom. L 16.47/lb')
        ->assertDontSee('pierde')
        ->assertDontSee('a pérdida');
});

it('del quintal dice a cuánto sale cada libra', function (): void {
    $frijol = mercaderia('Frijol rojo', '18.00', unidad: 'Libra');
    $quintal = empaqueDe($frijol, 'Quintal', '100', precio: '0');

    // L 1,700 el quintal = L 17.00 la libra.
    $pantalla = laEntradaNueva()->call('agregarVariante', $quintal->id);
    $clave = array_key_first($pantalla->get('data.lineas'));

    $pantalla->set("data.lineas.{$clave}.costo_unitario", '1700.00')
        // Sin existencia previa, el promedio ES esta compra: solo la libra.
        ->assertSee('L 17.00/lb')
        ->assertDontSee('prom.');

    expect(EntradaForm::etiquetaDe($quintal->id))->toBe('Frijol rojo · Quintal de 100 libras');
});

it('«frijoles» encuentra el frijol: sin plural, sin tildes, en cualquier orden', function (): void {
    // 14-oct-2026: Mauricio escribió «frijoles» y no salió nada.
    mercaderia('Frijol rojo', '18.00', unidad: 'Libra');
    mercaderia('Jabón de cuaba', '22.00');
    mercaderia('Arroz blanco', '16.00', unidad: 'Libra');
    mercaderia('Dulce de leche', '35.00');

    expect(array_values(EntradaForm::buscar('frijoles')))->toBe(['Frijol rojo · Libra'])
        ->and(array_values(EntradaForm::buscar('JABON')))->toBe(['Jabón de cuaba'])
        ->and(array_values(EntradaForm::buscar('arroces')))->toBe(['Arroz blanco · Libra'])
        ->and(array_values(EntradaForm::buscar('dulces')))->toBe(['Dulce de leche'])
        ->and(array_values(EntradaForm::buscar('rojos frijoles')))->toBe(['Frijol rojo · Libra'])
        ->and(EntradaForm::buscar('100%'))->toBe([]);
});

it('mientras se escribe sugiere, y con el lector a medio disparar no busca', function (): void {
    mercaderia('Frijol rojo', '18.00', unidad: 'Libra');

    laEntradaNueva()
        ->call('sugerencias', 'frijoles')
        ->assertReturned(fn (array $r): bool => count($r) === 1 && $r[0]['etiqueta'] === 'Frijol rojo · Libra')
        ->call('sugerencias', '7421000')
        ->assertReturned([])
        ->call('sugerencias', '10*frijol')
        ->assertReturned(fn (array $r): bool => count($r) === 1);
});
