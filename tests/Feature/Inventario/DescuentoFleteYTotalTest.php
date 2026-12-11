<?php

declare(strict_types=1);

use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\CostoDeEntrada;
use App\Domain\Inventario\LineaDeEntrada;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Entradas\Pages\ViewEntrada;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Models\Categoria;
use App\Models\Entrada;
use App\Models\EntradaLinea;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| DESCUENTO, FLETE, TOTAL DE LA FACTURA Y COSTO CON ISV (10-dic-2026)
|--------------------------------------------------------------------------
| Con las dos primeras facturas del súper: el precio impreso trae el ISV
| adentro (Factura 1: gravados L 6,079.00 ÷ 1.15 → ISV L 792.91, el mismo del
| recibo), hay descuentos por línea, el flete se quiere en el costo y el
| total de la factura sirve para ver si se cargó todo.
|
| GOLDEN, calculado a mano antes del código (§9.C9) — flete L 100.00:
|
|   Maggi caja (15 %)    1 × 1,030.00 − 10.00 = 1,020.00
|   Manteca (exenta)     1 × 1,225.00 −  5.00 = 1,220.00
|   Cuervo (18 %)        1 ×   599.95 −  0.00 =   599.95
|                                       suma = 2,839.95
|
|   flete: 35.92 · 42.96 · 21.13 = 100.01 → sobra −0.01 a la de mayor
|          importe (la manteca): 35.92 · 42.95 · 21.13 = 100.00
|
|   real        sin ISV                      c/u (4 dec)   al inventario
|   1,055.92  ÷ 1.15 = 918.191304…           918.1913       918.19
|   1,262.95  ÷ 1    = 1,262.95              1,262.9500   1,262.95
|     621.08  ÷ 1.18 = 526.338983…           526.3390       526.34
*/

function dfProducto(string $nombre, string $tasa = '0.1500', ?string $ganancia = null): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
        'ganancia'         => $ganancia,
    ]);

    return Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => '1.00',
        'costo'               => '0',
        'tasa_isv'            => $tasa,
        'controla_existencia' => true,
        'activo'              => true,
    ]);
}

function dfCaja(Variante $unidad, string $factor): Variante
{
    return Variante::create([
        'producto_id'         => $unidad->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'caja',
        'nombre_variante'     => 'Caja',
        'precio_venta'        => '0',
        'costo'               => '0',
        'tasa_isv'            => $unidad->tasa_isv,
        'controla_existencia' => true,
        'activo'              => true,
        'variante_base_id'    => $unidad->id,
        'factor_base'         => $factor,
    ]);
}

/**
 * @param list<LineaDeEntrada> $lineas
 */
function dfRegistrar(array $lineas, ?string $flete = null, ?string $total = null): Entrada
{
    /** @var User $usuario */
    $usuario = auth()->user();

    return app(RegistrarEntradaService::class)->registrar(
        Tienda::query()->activas()->firstOrFail(),
        $usuario,
        Carbon::today(),
        $lineas,
        flete: $flete,
        totalFactura: $total,
    );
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

it('GOLDEN · descuento, flete por importe con el sobrante a la mayor, y el ISV fuera del costo', function (): void {
    $calculo = CostoDeEntrada::calcular([
        ['cantidad' => '1', 'costo' => '1030.00', 'descuento' => '10.00', 'tasa' => '0.1500'],
        ['cantidad' => '1', 'costo' => '1225.00', 'descuento' => '5.00', 'tasa' => '0.0000'],
        ['cantidad' => '1', 'costo' => '599.95', 'descuento' => '0', 'tasa' => '0.1800'],
    ], '100.00', conIsv: true);

    expect($calculo['importe'])->toBe('2839.95')
        ->and(array_column($calculo['lineas'], 'importe'))->toBe(['1020.00', '1220.00', '599.95'])
        ->and(array_column($calculo['lineas'], 'flete'))->toBe(['35.92', '42.95', '21.13'])
        ->and(array_column($calculo['lineas'], 'costo_unitario'))->toBe(['918.1913', '1262.9500', '526.3390'])
        ->and(array_column($calculo['lineas'], 'subtotal'))->toBe(['918.19', '1262.95', '526.34'])
        ->and($calculo['valor'])->toBe('2707.48');
});

it('si los costos se escriben sin ISV, solo suma el flete y resta el descuento', function (): void {
    $calculo = CostoDeEntrada::calcular([
        ['cantidad' => '1', 'costo' => '1030.00', 'descuento' => '10.00', 'tasa' => '0.1500'],
        ['cantidad' => '1', 'costo' => '1225.00', 'descuento' => '5.00', 'tasa' => '0.0000'],
    ], '0', conIsv: false);

    expect(array_column($calculo['lineas'], 'costo_unitario'))->toBe(['1020.0000', '1220.0000'])
        ->and(array_column($calculo['lineas'], 'flete'))->toBe(['0.00', '0.00']);
});

it('el costo se escribe con ISV y se guarda sin él; apagado, queda igual', function (): void {
    expect(CostoConIsv::paraGuardar('17.25', '0.15'))->toBe('15.0000')
        ->and(CostoConIsv::paraMostrar('15', '0.15'))->toBe('17.2500')
        ->and(CostoConIsv::paraGuardar('599.95', '0.18'))->toBe('508.4322')
        ->and(CostoConIsv::paraGuardar('1225', '0'))->toBe('1225.0000')
        ->and(CostoConIsv::etiqueta())->toBe('Costo con ISV');

    config(['pos.negocios.abarroteria.costo_con_isv' => false]);

    expect(CostoConIsv::paraGuardar('17.25', '0.15'))->toBe('17.2500')
        ->and(CostoConIsv::etiqueta())->toBe('Costo');
});

// ── El registro ──────────────────────────────────────────────────────────

it('Uva espumante: 4 × 339.95 con L 260.00 de descuento entra a L 239.0870 sin ISV', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');

    $entrada = dfRegistrar([new LineaDeEntrada($uva->id, '4', '339.95', descuento: '260.00')]);
    $linea = EntradaLinea::query()->where('entrada_id', $entrada->id)->firstOrFail();

    // 1,359.80 − 260.00 = 1,099.80 pagado; ÷ 1.15 = 956.347826… ÷ 4 = 239.0870.
    expect($entrada->total)->toBe('1099.80')
        ->and($linea->costo_factura)->toBe('339.9500')
        ->and($linea->descuento)->toBe('260.00')
        ->and($linea->importe)->toBe('1099.80')
        ->and($linea->tasa_isv)->toBe('0.1500')
        ->and($linea->costo_unitario)->toBe('239.0870')
        ->and($linea->subtotal)->toBe('956.35')
        // El kardex guarda el valor a 2 decimales: 956.35 ÷ 4 = 239.0875.
        ->and(Existencia::query()->where('variante_id', $uva->id)->value('costo_promedio'))->toBe('239.0875');
});

it('el flete y el total de la factura quedan en la entrada; el total es lo pagado', function (): void {
    $maggi = dfProducto('CONSOME MAGGI');
    $manteca = dfProducto('MANTECA CLOVER', tasa: '0.0000');
    $cuervo = dfProducto('JOSE CUERVO', tasa: '0.1800');

    $entrada = dfRegistrar([
        new LineaDeEntrada($maggi->id, '1', '1030.00', descuento: '10.00'),
        new LineaDeEntrada($manteca->id, '1', '1225.00', descuento: '5.00'),
        new LineaDeEntrada($cuervo->id, '1', '599.95'),
    ], flete: '100', total: '2900.00');

    expect($entrada->total)->toBe('2839.95')
        ->and($entrada->flete)->toBe('100.00')
        ->and($entrada->total_factura)->toBe('2900.00')
        ->and(EntradaLinea::query()->where('entrada_id', $entrada->id)->orderBy('id')->pluck('subtotal')->all())
        ->toBe(['918.19', '1262.95', '526.34']);
});

it('la caja de consomé con ISV sugiere L 31 la ristra, no L 36', function (): void {
    // 1,030.00 por 40 ristras, con ISV. Sin ISV: 895.6522 la caja, 22.3913
    // la ristra; × 1.20 × 1.15 = 30.90 → al lempira, 31.00. Sumando el ISV
    // dos veces habría sido 25.75 × 1.20 × 1.15 = 35.54 → 36.00.
    $ristra = dfProducto('CONSOME MAGGI RES', ganancia: '20');
    $caja = dfCaja($ristra, '40');

    dfRegistrar([new LineaDeEntrada($caja->id, '1', '1030.00')]);

    $costo = (string) Existencia::query()->where('variante_id', $ristra->id)->value('costo_promedio');

    expect($costo)->toBe('22.3913')
        ->and(PrecioSugeridoService::precioPara($costo, '20', '0.15'))->toBe('31.00');
});

it('rechaza un descuento mayor que la línea, un flete negativo y un flete sin nada que valga', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');

    expect(fn () => dfRegistrar([new LineaDeEntrada($uva->id, '1', '100.00', descuento: '100.01')]))
        ->toThrow(InventarioException::class, 'no puede ser negativo ni pasar')
        ->and(fn () => dfRegistrar([new LineaDeEntrada($uva->id, '1', '100.00')], flete: '-5'))
        ->toThrow(InventarioException::class, 'sin signo menos')
        ->and(fn () => dfRegistrar([new LineaDeEntrada($uva->id, '1', '0')], flete: '20'))
        ->toThrow(InventarioException::class, 'todas están a L 0.00')
        ->and(Entrada::query()->count())->toBe(0);
});

it('la base rechaza descuento y flete negativos (CHECK)', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');
    $entrada = dfRegistrar([new LineaDeEntrada($uva->id, '1', '100.00')]);

    expect(fn () => DB::table('entrada_lineas')->insert([
        'entrada_id'     => $entrada->id, 'variante_id' => $uva->id, 'descripcion' => 'X', 'cantidad' => 1,
        'costo_unitario' => 1, 'subtotal' => 1, 'descuento' => -1, 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class)
        ->and(fn () => DB::table('entradas')->where('id', $entrada->id)->update(['flete' => -1]))
        ->toThrow(QueryException::class);
});

it('la próxima compra se llena con el costo de la factura, no con el del kardex', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');
    dfRegistrar([new LineaDeEntrada($uva->id, '4', '339.95', descuento: '260.00')]);

    expect(EntradaForm::ultimoCosto($uva->id))->toBe('339.95')
        // El promedio (sin ISV) se escribe con su ISV para llenar una línea.
        ->and(Dinero::redondear(EntradaForm::comoEnFactura($uva->id, '239.0875')))->toBe('274.95');
});

// ── La pantalla ──────────────────────────────────────────────────────────

it('la pantalla muestra lo cargado, el flete y cuánto falta para la factura', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'total_factura' => '1200.00',
            'flete'         => '50.00',
            'lineas'        => [['variante_id' => $uva->id, 'cantidad' => '4', 'costo_unitario' => '339.95', 'descuento' => '260.00']],
        ])
        ->assertSee('Total cargado')
        ->assertSee('L 1,099.80')
        ->assertSee('Flete · repartido en el costo')
        ->assertSee('Faltan L 100.20 por cargar')
        // 1,099.80 + 50 = 1,149.80 ÷ 4 = 287.45 con ISV la unidad.
        ->assertSee('+ flete L 50.00 · L 287.45/u');
});

it('si no cuadra con la factura pide confirmar; con la casilla marcada registra', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');
    $datos = [
        'fecha_operacion' => Carbon::today()->toDateString(),
        'total_factura'   => '1200.00',
        'lineas'          => [['variante_id' => $uva->id, 'cantidad' => '4', 'costo_unitario' => '339.95', 'descuento' => '260.00']],
    ];

    Livewire::test(CreateEntrada::class)
        ->fillForm($datos)
        ->call('create')
        ->assertHasFormErrors(['registrar_con_diferencia' => 'accepted']);

    expect(Entrada::query()->count())->toBe(0);

    Livewire::test(CreateEntrada::class)
        ->fillForm([...$datos, 'registrar_con_diferencia' => true])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Entrada::query()->firstOrFail()->total_factura)->toBe('1200.00');
});

it('si cuadra lo dice, y no pide nada', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'total_factura'   => '1099.80',
            'lineas'          => [['variante_id' => $uva->id, 'cantidad' => '4', 'costo_unitario' => '339.95', 'descuento' => '260.00']],
        ])
        ->assertSee('Cuadra con la factura')
        ->call('create')
        ->assertHasNoFormErrors();

    $entrada = Entrada::query()->firstOrFail();

    Livewire::test(ViewEntrada::class, ['record' => $entrada->getRouteKey()])
        ->assertSee('Cuadra con la factura')
        ->assertSee('L 260.00')
        ->assertSee('Al inventario L 956.35 · sin ISV');
});

it('un descuento mayor que la línea no pasa el formulario', function (): void {
    $uva = dfProducto('UVA ESPUMANTE');

    Livewire::test(CreateEntrada::class)
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [['variante_id' => $uva->id, 'cantidad' => '1', 'costo_unitario' => '100.00', 'descuento' => '150.00']],
        ])
        ->call('create')
        ->assertHasErrors();

    expect(Entrada::query()->count())->toBe(0);
});
