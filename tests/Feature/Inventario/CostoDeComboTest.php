<?php

declare(strict_types=1);

use App\Domain\Inventario\RepartoDeCombo;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\SurtidoService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| EL COSTO DE UN COMBO, REPARTIDO (11-dic-2026)
|--------------------------------------------------------------------------
| Mauricio: "compramos una promoción de un champú y un acondicionador, el
| champú de 700 ml y el acondicionador de 300; el costo total fue de 1,000.
| Un cliente se quiere llevar solo el champú o solo el acondicionador".
|
| GOLDEN, a mano (compra en paquete: según el precio de cada uno suelto):
|
|   Champú 700 ml          L 750   750 ÷ 1,200 = 62.5 %   → L 625.00
|   Acondicionador 300 ml  L 450   450 ÷ 1,200 = 37.5 %   → L 375.00
|
| Con 20 % de ganancia y 15 % de ISV, el precio que sale de ese costo es el
| que ya tenían: 625 ÷ 1.15 = 543.4783 × 1.20 × 1.15 = 750.00, y
| 375 ÷ 1.15 = 326.0870 × 1.20 × 1.15 = 450.00. Mismo margen para los dos.
*/

const CC_CHAMPU = '7401000000010';
const CC_ACONDICIONADOR = '7401000000027';
const CC_COMBO = '7401000000034';

function ccProducto(string $nombre, string $codigo, string $precio, string $costo = '0'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
        'ganancia'         => '20',
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => $costo,
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);

    return $variante;
}

/**
 * La promoción: un champú y un acondicionador, con el código del paquete.
 *
 * @return array{0: Variante, 1: Variante, 2: Variante} champú, acondicionador y el combo
 */
function ccPromo(string $precioAcondicionador = '450.00', string $costoAcondicionador = '0'): array
{
    $champu = ccProducto('CHAMPU 700 ML', CC_CHAMPU, '750.00');
    $acondicionador = ccProducto('ACONDICIONADOR 300 ML', CC_ACONDICIONADOR, $precioAcondicionador, $costoAcondicionador);

    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'surtido')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'PROMO CHAMPU + ACONDICIONADOR',
        'slug'             => 'promo-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    $combo = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => '1150.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $combo->id, 'codigo' => CC_COMBO, 'es_principal' => true]);

    app(SurtidoService::class)->guardar($combo, [
        ['componente_id' => $champu->id, 'cantidad' => '1'],
        ['componente_id' => $acondicionador->id, 'cantidad' => '1'],
    ]);

    return [$champu, $acondicionador, $combo];
}

/**
 * @param Testable<CreateEntrada> $pantalla
 *
 * @return array<int, array<string, mixed>> por variante
 */
function ccLineas(Testable $pantalla): array
{
    /** @var array<string, array<string, mixed>> $lineas */
    $lineas = $pantalla->get('data.lineas');

    return collect($lineas)->filter(fn (array $l): bool => filled($l['variante_id'] ?? null))->keyBy('variante_id')->all();
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

// ── La cuenta ────────────────────────────────────────────────────────────

it('GOLDEN · L 1,000 entre un champú de L 750 y un acondicionador de L 450 son L 625 y L 375', function (): void {
    $reparto = RepartoDeCombo::repartir('1000', [
        ['variante_id' => 1, 'cantidad' => '1', 'peso' => '750.00'],
        ['variante_id' => 2, 'cantidad' => '1', 'peso' => '450.00'],
    ]);

    expect($reparto['partes'])->toBe([1 => '625.00', 2 => '375.00'])
        ->and($reparto['costos'])->toBe([1 => '625.0000', 2 => '375.0000'])
        ->and($reparto['por_igual'])->toBeFalse();
});

it('cuenta lo que trae de cada uno: 2 champús y 1 acondicionador', function (): void {
    // Valores 1,500 y 450 de 1,950: 769.2307… → 769.23 y 230.7692… → 230.77.
    $reparto = RepartoDeCombo::repartir('1000', [
        ['variante_id' => 1, 'cantidad' => '2', 'peso' => '750.00'],
        ['variante_id' => 2, 'cantidad' => '1', 'peso' => '450.00'],
    ]);

    expect($reparto['partes'])->toBe([1 => '769.23', 2 => '230.77'])
        ->and($reparto['costos'])->toBe([1 => '384.6150', 2 => '230.7700']);
});

it('lo que sobra por redondeo va a la parte más grande y suma exacto', function (): void {
    $reparto = RepartoDeCombo::repartir('100', [
        ['variante_id' => 1, 'cantidad' => '1', 'peso' => '10'],
        ['variante_id' => 2, 'cantidad' => '1', 'peso' => '10'],
        ['variante_id' => 3, 'cantidad' => '1', 'peso' => '10'],
    ]);

    expect($reparto['partes'])->toBe([1 => '33.34', 2 => '33.33', 3 => '33.33']);
});

it('si alguno no tiene con qué medirse, reparte por igual y lo dice', function (): void {
    $reparto = RepartoDeCombo::repartir('1000', [
        ['variante_id' => 1, 'cantidad' => '1', 'peso' => '750.00'],
        ['variante_id' => 2, 'cantidad' => '1', 'peso' => null],
    ]);

    expect($reparto['partes'])->toBe([1 => '500.00', 2 => '500.00'])
        ->and($reparto['por_igual'])->toBeTrue();
});

// ── La entrada ───────────────────────────────────────────────────────────

it('escanear el combo pregunta cuánto costó, con lo que trae y a cuánto se vende cada uno', function (): void {
    [, , $combo] = ccPromo();

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', '6*'.CC_COMBO)
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'combo'
            && $r['combo']['id'] === $combo->id
            && $r['combo']['combos'] === 6
            && $r['combo']['titulo'] === 'PROMO CHAMPU + ACONDICIONADOR'
            && $r['combo']['por_igual'] === false
            && array_column($r['combo']['partes'], 'precio') === ['L 750.00', 'L 450.00']
            // "Costo con ISV si es gravado, solo costo si es exento."
            && $r['combo']['isv'] === 'con ISV'
            && array_column($r['combo']['partes'], 'isv') === ['con ISV', 'con ISV'])
        // Todavía no agrega nada: espera el costo.
        ->assertSet('data.lineas', fn (mixed $lineas): bool => collect((array) $lineas)->filter(fn ($l) => filled($l['variante_id'] ?? null))->isEmpty());
});

it('el combo dice cómo se escribe su costo: con ISV, solo el costo, o con ISV lo gravado', function (): void {
    [, $acondicionador, $combo] = ccPromo();

    // El acondicionador exento: el combo trae uno de cada cosa.
    $acondicionador->update(['tasa_isv' => '0.0000']);

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', CC_COMBO)
        ->assertReturned(fn (array $r): bool => $r['combo']['isv'] === 'con ISV lo gravado'
            && array_column($r['combo']['partes'], 'isv') === ['con ISV', 'exento']);

    // La tienda que escribe el costo sin ISV no necesita la nota.
    config(['pos.negocios.abarroteria.costo_con_isv' => false]);

    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', CC_COMBO)
        ->assertReturned(fn (array $r): bool => $r['combo']['isv'] === ''
            && array_column($r['combo']['partes'], 'isv') === ['', '']);
});

it('6 combos a L 1,000 entran como 6 champús a L 625 y 6 acondicionadores a L 375, y los precios no se mueven', function (): void {
    [$champu, $acondicionador, $combo] = ccPromo();

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('recibirCombo', $combo->id, 6, '1000')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'agregado' && str_contains($r['mensaje'], 'según el precio de cada uno'));

    $lineas = ccLineas($pantalla);

    expect($lineas[$champu->id]['cantidad'])->toBe('6')
        ->and($lineas[$champu->id]['costo_unitario'])->toBe('625.00')
        ->and($lineas[$acondicionador->id]['costo_unitario'])->toBe('375.00');

    $pantalla->set('data.fecha_operacion', Carbon::today()->toDateString())
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Entrada::query()->firstOrFail()->total)->toBe('6000.00')
        ->and(Existencia::query()->where('variante_id', $champu->id)->value('costo_promedio'))->toBe('543.4783')
        // Con la misma ganancia, el costo repartido da el precio que ya tenían.
        ->and((string) $champu->refresh()->precio_venta)->toBe('750.00')
        ->and((string) $acondicionador->refresh()->precio_venta)->toBe('450.00');
});

it('sin precio, usa el que daría su ganancia sobre su costo', function (): void {
    // Acondicionador sin precio, con costo 260.8696 (300 con ISV) y 20 %:
    // 260.8696 × 1.20 × 1.15 = 360.00. De 1,110: 675.68 y 324.32.
    [$champu, $acondicionador, $combo] = ccPromo(precioAcondicionador: '0', costoAcondicionador: '260.8696');

    $lineas = ccLineas(Livewire::test(CreateEntrada::class)->call('recibirCombo', $combo->id, 1, '1000'));

    expect($lineas[$champu->id]['costo_unitario'])->toBe('675.68')
        ->and($lineas[$acondicionador->id]['costo_unitario'])->toBe('324.32');
});

it('sin precio ni costo reparte por igual, y al registrar la ganancia le pone el precio', function (): void {
    [, $acondicionador, $combo] = ccPromo(precioAcondicionador: '0');

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', CC_COMBO)
        ->assertReturned(fn (array $r): bool => $r['combo']['por_igual'] === true)
        ->call('recibirCombo', $combo->id, 1, '1000')
        ->assertReturned(fn (array $r): bool => str_contains($r['mensaje'], 'Repartido por igual'));

    expect(ccLineas($pantalla)[$acondicionador->id]['costo_unitario'])->toBe('500.00');

    $pantalla->set('data.fecha_operacion', Carbon::today()->toDateString())
        ->call('create')
        ->assertHasNoFormErrors();

    // "Sobre ese costo el margen de ganancia": 500 ÷ 1.15 × 1.20 × 1.15 = 600.
    expect((string) $acondicionador->refresh()->precio_venta)->toBe('600.00');
});

it('si el champú ya estaba en la entrada, la línea queda con el promedio de las dos compras', function (): void {
    [$champu, , $combo] = ccPromo();

    $pantalla = Livewire::test(CreateEntrada::class)->call('agregarPorTexto', '2*'.CC_CHAMPU);
    $clave = (string) array_key_first(array_filter((array) $pantalla->get('data.lineas'), fn ($l) => filled($l['variante_id'] ?? null)));
    $pantalla->set("data.lineas.{$clave}.costo_unitario", '700.00')
        ->call('recibirCombo', $combo->id, 1, '1000');

    // (2 × 700 + 1 × 625) ÷ 3 = 675.
    expect(ccLineas($pantalla)[$champu->id]['cantidad'])->toBe('3')
        ->and(ccLineas($pantalla)[$champu->id]['costo_unitario'])->toBe('675.00');
});

it('rechaza combos con decimales y un costo negativo', function (): void {
    [, , $combo] = ccPromo();

    Livewire::test(CreateEntrada::class)
        ->call('recibirCombo', $combo->id, '1.5', '1000')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error')
        ->call('recibirCombo', $combo->id, 1, '-5')
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'sin signo menos'));
});

it('lo de cada uno se puede poner a mano, si suma lo del combo (14-dic-2026)', function (): void {
    [$champu, $acondicionador, $combo] = ccPromo();

    // La pantalla ya trae con qué hacer la cuenta mientras se escribe.
    Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', CC_COMBO)
        ->assertReturned(fn (array $r): bool => $r['combo']['partes'][0]['id'] === $champu->id && $r['combo']['partes'][0]['peso'] === '750.00');

    // No suma: 700 + 250 = 950 de 1,000.
    Livewire::test(CreateEntrada::class)
        ->call('recibirCombo', $combo->id, 1, '1000', [$champu->id => '700', $acondicionador->id => '250'])
        ->assertReturned(fn (array $r): bool => $r['estado'] === 'error' && str_contains($r['mensaje'], 'Tiene que dar lo mismo'));

    // 700 + 300 = 1,000: entra así.
    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('recibirCombo', $combo->id, 1, '1000', [$champu->id => '700', $acondicionador->id => '300'])
        ->assertReturned(fn (array $r): bool => str_contains($r['mensaje'], 'Con lo que pusiste de cada uno'));

    expect(ccLineas($pantalla)[$champu->id]['costo_unitario'])->toBe('700.00')
        ->and(ccLineas($pantalla)[$acondicionador->id]['costo_unitario'])->toBe('300.00');
});

it('con el tamaño de cada uno, el costo se reparte por ml (14-dic-2026)', function (): void {
    // "Que calcule cuánto sale cada ml y a ese costo cada botella":
    // 1,000 ÷ (700 + 300) = L 1 el ml → champú 700.00, acondicionador 300.00.
    [$champu, $acondicionador, $combo] = ccPromo();

    app(SurtidoService::class)->guardar($combo, [
        ['componente_id' => $champu->id, 'cantidad' => '1', 'medida' => '700'],
        ['componente_id' => $acondicionador->id, 'cantidad' => '1', 'medida' => '300'],
    ]);

    $pantalla = Livewire::test(CreateEntrada::class)
        ->call('agregarPorTexto', CC_COMBO)
        ->assertReturned(fn (array $r): bool => $r['combo']['por_tamano'] === true && $r['combo']['partes'][0]['tamano'] === '700')
        ->call('recibirCombo', $combo->id, 1, '1000')
        ->assertReturned(fn (array $r): bool => str_contains($r['mensaje'], 'según el tamaño'));

    expect(ccLineas($pantalla)[$champu->id]['costo_unitario'])->toBe('700.00')
        ->and(ccLineas($pantalla)[$acondicionador->id]['costo_unitario'])->toBe('300.00');

    // 500 ml y 500 ml: mitad y mitad.
    app(SurtidoService::class)->guardar($combo, [
        ['componente_id' => $champu->id, 'cantidad' => '1', 'medida' => '500'],
        ['componente_id' => $acondicionador->id, 'cantidad' => '1', 'medida' => '500'],
    ]);

    $lineas = ccLineas(Livewire::test(CreateEntrada::class)->call('recibirCombo', $combo->id, 1, '1000'));

    expect($lineas[$champu->id]['costo_unitario'])->toBe('500.00')
        ->and($lineas[$acondicionador->id]['costo_unitario'])->toBe('500.00');
});
