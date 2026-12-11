<?php

declare(strict_types=1);

use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoEntrada;
use App\Enums\FormaPago;
use App\Enums\TipoMovimiento;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Inventario\AjustarExistenciaService;
use App\Services\Inventario\AnularEntradaService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\Dinero;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| INVENTARIO: ENTRADAS, KARDEX Y COSTO PROMEDIO (13-oct-2026)
|--------------------------------------------------------------------------
| Lo que se prueba acá es plata: el costo de lo vendido, el valor de lo que
| hay en el estante, y que la existencia diga lo mismo que el kardex. Los
| números de los golden tests se calcularon a mano antes de escribir el
| código (§9.C9) y no se tocan sin recalcularlos.
*/

function conInventario(string $nombre, string $costo = '0', string $precio = '25.00', string $unidad = 'Unidad'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', $unidad)->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    return Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'unidad',
        'nombre_variante'     => 'Unidad',
        'precio_venta'        => $precio,
        'costo'               => $costo,
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);
}

function presentacionDe(Variante $base, string $nombre, string $factor, string $precio): Variante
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
        'variante_base_id'    => $base->id,
        'factor_base'         => $factor,
        'activo'              => true,
    ]);
}

/**
 * @param array<int, array{0: Variante, 1: string, 2: string}> $lineas [variante, cantidad, costo]
 */
function registrarEntrada(array $lineas, ?string $proveedor = 'Distribuidora del Occidente'): Entrada
{
    return app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: array_map(static fn (array $l): LineaDeEntrada => new LineaDeEntrada($l[0]->id, $l[1], $l[2]), $lineas),
        proveedor: $proveedor,
    );
}

function venderDelEstante(CajaSesion $sesion, Variante $variante, string $cantidad): Venta
{
    $total = Dinero::redondear(Dinero::multiplicar($variante->precio_venta, $cantidad));

    return cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [new LineaDeVenta($variante->id, 'Producto', $cantidad, (string) $variante->precio_venta, '0.1500', (string) $variante->costo)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $total)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

function existenciaDe(Variante $variante): Existencia
{
    return Existencia::query()
        ->where('tienda_id', laTienda()->id)
        ->where('variante_id', $variante->varianteDeExistencia()->id)
        ->firstOrFail();
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    // Estos números son del kardex con el costo tal como se escribe. El costo
    // con ISV (10-dic-2026) tiene su archivo: DescuentoFleteYTotalTest.
    config(['pos.negocios.abarroteria.costo_con_isv' => false]);
});

// ── Golden test §9.C9.2 ───────────────────────────────────────────────────

it('GOLDEN §9.C9.2 · costo promedio ponderado y residuo de inventario', function (): void {
    $perfume = conInventario('Perfume 100 ml', precio: '1250.00');

    // Entrada 1: 12 u a L 705.00 → valor 8,460.00
    registrarEntrada([[$perfume, '12', '705.00']]);
    expect(existenciaDe($perfume)->valor)->toBe('8460.00');

    // Entrada 2: 7 u a L 762.50 → valor 13,797.50, existencia 19
    registrarEntrada([[$perfume, '7', '762.50']]);

    $existencia = existenciaDe($perfume);
    expect($existencia->cantidad)->toBe('19.000')
        ->and($existencia->valor)->toBe('13797.50')
        // 13,797.50 ÷ 19 = 726.18421… → 4 decimales, no 2.
        ->and($existencia->costo_promedio)->toBe('726.1842');

    // Venta de 3 → costo de venta 2,178.55; existencia 16, valor 11,618.95
    $sesion = turnoAbierto();
    $venta = venderDelEstante($sesion, $perfume, '3');

    $costoVendido = Dinero::redondear(Dinero::multiplicar(
        $venta->lineas()->firstOrFail()->costo_unitario,
        '3',
    ));

    expect($costoVendido)->toBe('2178.55')
        ->and(existenciaDe($perfume)->cantidad)->toBe('16.000')
        ->and(existenciaDe($perfume)->valor)->toBe('11618.95');

    // Se agota: la última salida se lleva el residuo y el valor queda en 0.00 EXACTO.
    venderDelEstante($sesion, $perfume, '16');

    expect(existenciaDe($perfume)->cantidad)->toBe('0.000')
        ->and(existenciaDe($perfume)->valor)->toBe('0.00');
});

// ── Presentaciones que comparten existencia ───────────────────────────────

it('comprar 10 fardos de 24 mete 240 Cocas al costo de cada una', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    $fardo = presentacionDe($coca, 'Fardo 24', '24', '550.00');

    registrarEntrada([[$fardo, '10', '300.00']]);

    $existencia = existenciaDe($coca);

    expect($existencia->cantidad)->toBe('240.000')
        ->and($existencia->valor)->toBe('3000.00')
        ->and($existencia->costo_promedio)->toBe('12.5000')
        // El fardo no tiene existencia propia: descuenta de la Coca suelta.
        ->and(Existencia::query()->where('variante_id', $fardo->id)->exists())->toBeFalse();
});

it('vender un fardo descuenta 24 Cocas y congela el costo del fardo entero', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    $fardo = presentacionDe($coca, 'Fardo 24', '24', '550.00');
    registrarEntrada([[$fardo, '10', '300.00']]);

    $sesion = turnoAbierto();
    $venta = venderDelEstante($sesion, $fardo, '1');
    venderDelEstante($sesion, $coca, '2');

    expect(existenciaDe($coca)->cantidad)->toBe('214.000')
        // 24 × 12.50: el margen del fardo se calcula contra el fardo.
        ->and($venta->lineas()->firstOrFail()->costo_unitario)->toBe('300.0000');

    // Con el TIPO de referencia: una entrada y una venta pueden tener el mismo
    // id, y entonces este query agarraba el movimiento de la entrada (+240).
    $movimiento = MovimientoInventario::query()
        ->where('referencia_type', $venta->getMorphClass())
        ->where('referencia_id', $venta->id)
        ->firstOrFail();

    expect($movimiento->variante_id)->toBe($coca->id)
        ->and($movimiento->cantidad)->toBe('-24.000')
        ->and($movimiento->tipo)->toBe(TipoMovimiento::Venta);
});

// ── Vender sin existencia ─────────────────────────────────────────────────

it('sin permiso, vender lo que no hay se niega y no deja rastro', function (): void {
    laTienda()->update(['permitir_existencia_negativa' => false]);
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '1', '12.50']]);

    $sesion = turnoAbierto();

    expect(fn () => venderDelEstante($sesion, $coca, '2'))
        ->toThrow(InventarioException::class, 'el sistema tiene 1 y se piden 2');

    // Ni venta, ni movimiento, ni correlativo quemado: la siguiente es la 000001.
    expect(Venta::query()->count())->toBe(0)
        ->and(existenciaDe($coca)->cantidad)->toBe('1.000')
        ->and(venderDelEstante($sesion, $coca, '1')->numero)->toBe('PRINCIPAL-000001');
});

it('con permiso, vende igual, queda en negativo y marcado para revisar', function (): void {
    laTienda()->update(['permitir_existencia_negativa' => true]);
    $coca = conInventario('Coca-Cola 600 ml', costo: '12.00');

    $venta = venderDelEstante(turnoAbierto(), $coca, '2');

    $existencia = existenciaDe($coca);
    // Con el TIPO de referencia: una entrada y una venta pueden tener el mismo
    // id, y entonces este query agarraba el movimiento de la entrada (+240).
    $movimiento = MovimientoInventario::query()
        ->where('referencia_type', $venta->getMorphClass())
        ->where('referencia_id', $venta->id)
        ->firstOrFail();

    expect($existencia->cantidad)->toBe('-2.000')
        ->and($existencia->revisar)->toBeTrue()
        ->and($movimiento->sin_existencia)->toBeTrue()
        // Antes de la primera entrada no hay promedio: el costo es el digitado.
        // Vender a costo cero inflaría el margen de esa venta para siempre.
        ->and($venta->lineas()->firstOrFail()->costo_unitario)->toBe('12.0000');
});

it('la entrada que llega después tapa el hueco, pero la marca queda hasta que alguien cuente', function (): void {
    laTienda()->update(['permitir_existencia_negativa' => true]);
    $coca = conInventario('Coca-Cola 600 ml', costo: '12.00');
    venderDelEstante(turnoAbierto(), $coca, '2');

    registrarEntrada([[$coca, '10', '12.50']]);

    expect(existenciaDe($coca)->cantidad)->toBe('8.000')
        ->and(existenciaDe($coca)->revisar)->toBeTrue();

    // Contó y había 8: coincide, no hay nada que mover, y la marca se apaga.
    $movimiento = app(AjustarExistenciaService::class)
        ->ajustar(laTienda(), $coca, '8', elCajero(), 'Conteo después de vender sin existencia');

    expect($movimiento)->toBeNull()
        ->and(existenciaDe($coca)->revisar)->toBeFalse();
});

it('la base no deja una existencia negativa sin la marca de revisar', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '1', '12.50']]);

    // Insert/update crudo: la defensa es el CHECK, no el código (§9.C4).
    expect(fn () => DB::table('existencias')->where('variante_id', $coca->id)->update(['cantidad' => -1, 'revisar' => false]))
        ->toThrow(QueryException::class, 'existencias_negativa_solo_marcada');
});

// ── Anulaciones ───────────────────────────────────────────────────────────

it('anular una venta devuelve al estante al costo con que salió, no al de hoy', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '10', '10.00']]);

    $sesion = turnoAbierto();
    $venta = venderDelEstante($sesion, $coca, '4');      // sale a 10.00 → 40.00

    registrarEntrada([[$coca, '10', '20.00']]);          // 6 + 10 = 16 u, 60 + 200 = 260.00
    expect(existenciaDe($coca)->costo_promedio)->toBe('16.2500');

    cobrador()->anular($venta, elCajero(), 'La clienta se arrepintió');

    // Vuelven 4 a 10.00: 20 u, 300.00, promedio 15.00 — no 16.25.
    $existencia = existenciaDe($coca);
    expect($existencia->cantidad)->toBe('20.000')
        ->and($existencia->valor)->toBe('300.00')
        ->and($existencia->costo_promedio)->toBe('15.0000');
});

it('con el turno de ayer abierto, la salida y la vuelta van al kardex con la fecha de HOY', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '10', '10.00']]);

    $sesion = turnoAbierto();
    // El turno quedó abierto desde ayer (14-oct-2026: ya no presta su fecha).
    $sesion->update(['fecha_operacion' => Carbon::today()->subDay()->toDateString()]);

    $venta = venderDelEstante($sesion->refresh(), $coca, '2');
    cobrador()->anular($venta, elCajero(), 'Se equivocó de producto');

    $fechas = MovimientoInventario::query()
        ->where('referencia_type', $venta->getMorphClass())
        ->where('referencia_id', $venta->id)
        ->pluck('fecha_operacion')
        ->map(fn (Carbon $f): string => $f->toDateString())
        ->unique()
        ->values()
        ->all();

    expect($venta->fecha_operacion->toDateString())->toBe(Carbon::today()->toDateString())
        ->and($fechas)->toBe([Carbon::today()->toDateString()]);
});

it('anular dos veces la misma venta no devuelve dos veces la mercadería', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '10', '10.00']]);
    $venta = venderDelEstante(turnoAbierto(), $coca, '4');

    cobrador()->anular($venta, elCajero(), 'Doble clic');
    cobrador()->anular($venta, elCajero(), 'Doble clic');

    expect(existenciaDe($coca)->cantidad)->toBe('10.000')
        ->and(MovimientoInventario::query()->where('tipo', TipoMovimiento::AnulacionVenta)->count())->toBe(1);
});

it('anular la segunda entrada del golden deja el promedio como estaba antes', function (): void {
    $perfume = conInventario('Perfume 100 ml');
    registrarEntrada([[$perfume, '12', '705.00']]);
    $segunda = registrarEntrada([[$perfume, '7', '762.50']]);

    $anulada = app(AnularEntradaService::class)->anular($segunda, elCajero(), 'Era de otra sucursal');

    $existencia = existenciaDe($perfume);
    expect($anulada->estado)->toBe(EstadoEntrada::Anulada)
        ->and($anulada->motivo_anulacion)->toBe('Era de otra sucursal')
        ->and($existencia->cantidad)->toBe('12.000')
        ->and($existencia->valor)->toBe('8460.00')
        ->and($existencia->costo_promedio)->toBe('705.0000');
});

it('una entrada no se anula dos veces ni sin motivo', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    $entrada = registrarEntrada([[$coca, '10', '10.00']]);

    expect(fn () => app(AnularEntradaService::class)->anular($entrada, elCajero(), '  '))
        ->toThrow(InventarioException::class);

    app(AnularEntradaService::class)->anular($entrada, elCajero(), 'Duplicada');

    expect(fn () => app(AnularEntradaService::class)->anular($entrada, elCajero(), 'Otra vez'))
        ->toThrow(InventarioException::class, 'ya estaba anulada');
});

it('no deja anular una entrada que ya se vendió, si la tienda no vende sin existencia', function (): void {
    laTienda()->update(['permitir_existencia_negativa' => false]);
    $coca = conInventario('Coca-Cola 600 ml');
    $entrada = registrarEntrada([[$coca, '10', '10.00']]);
    venderDelEstante(turnoAbierto(), $coca, '6');

    expect(fn () => app(AnularEntradaService::class)->anular($entrada, elCajero(), 'Error'))
        ->toThrow(InventarioException::class);

    expect($entrada->refresh()->estado)->toBe(EstadoEntrada::Registrada)
        ->and(existenciaDe($coca)->cantidad)->toBe('4.000');
});

// ── Ajustes ───────────────────────────────────────────────────────────────

it('el ajuste deja la existencia en lo contado y valoriza la diferencia al promedio', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '10', '10.00']]);

    $merma = app(AjustarExistenciaService::class)->ajustar(laTienda(), $coca, '7', elCajero(), 'Tres latas golpeadas');

    expect($merma?->cantidad)->toBe('-3.000')
        ->and($merma?->valor)->toBe('-30.00')
        ->and($merma?->motivo)->toBe('Tres latas golpeadas')
        ->and(existenciaDe($coca)->valor)->toBe('70.00');

    app(AjustarExistenciaService::class)->ajustar(laTienda(), $coca, '12', elCajero(), 'Apareció una caja en bodega');

    expect(existenciaDe($coca)->cantidad)->toBe('12.000')
        ->and(existenciaDe($coca)->valor)->toBe('120.00');
});

it('un ajuste sin motivo o a una cantidad negativa se rechaza', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '10', '10.00']]);

    expect(fn () => app(AjustarExistenciaService::class)->ajustar(laTienda(), $coca, '5', elCajero(), ''))
        ->toThrow(InventarioException::class)
        ->and(fn () => app(AjustarExistenciaService::class)->ajustar(laTienda(), $coca, '-1', elCajero(), 'Conteo'))
        ->toThrow(InventarioException::class);
});

// ── Entradas ──────────────────────────────────────────────────────────────

it('la entrada lleva su número, su total y sus líneas congeladas', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    $fardo = presentacionDe($coca, 'Fardo 24', '24', '550.00');
    $frijol = conInventario('Frijol rojo', unidad: 'Libra');

    $primera = registrarEntrada([[$fardo, '10', '300.00'], [$frijol, '100.5', '14.25']]);
    $segunda = registrarEntrada([[$coca, '6', '12.50']]);

    // 3,000.00 + 1,432.13 (100.5 × 14.25 = 1,432.125 → 1,432.13)
    expect($primera->numero)->toBe('PRINCIPAL-000001')
        ->and($segunda->numero)->toBe('PRINCIPAL-000002')
        ->and($primera->total)->toBe('4432.13')
        ->and($primera->lineas()->count())->toBe(2)
        ->and($primera->lineas()->where('variante_id', $fardo->id)->value('descripcion'))->toBe($coca->producto->nombre.' Fardo 24');
});

it('no registra entradas de lo que no lleva inventario', function (): void {
    $latte = conInventario('Latte');
    $latte->update(['controla_existencia' => false]);

    expect(fn () => registrarEntrada([[$latte, '1', '10.00']]))
        ->toThrow(InventarioException::class, 'no lleva inventario');
});

it('no acepta medio fardo, pero sí media libra', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    $frijol = conInventario('Frijol rojo', unidad: 'Libra');

    expect(fn () => registrarEntrada([[$coca, '10.5', '12.50']]))->toThrow(InventarioException::class);

    registrarEntrada([[$frijol, '10.5', '14.00']]);
    expect(existenciaDe($frijol)->cantidad)->toBe('10.500');
});

it('una entrada sin líneas no se registra', function (): void {
    expect(fn () => app(RegistrarEntradaService::class)->registrar(laTienda(), elCajero(), Carbon::today(), []))
        ->toThrow(InventarioException::class);
});

// ── El kardex ─────────────────────────────────────────────────────────────

it('la existencia materializada cuadra EXACTO con la suma del kardex (§8.3 #5)', function (): void {
    laTienda()->update(['permitir_existencia_negativa' => true]);
    $coca = conInventario('Coca-Cola 600 ml', costo: '11.00');
    $fardo = presentacionDe($coca, 'Fardo 24', '24', '550.00');
    $sesion = turnoAbierto();

    venderDelEstante($sesion, $coca, '3');                      // sin existencia
    registrarEntrada([[$fardo, '5', '297.00']]);
    $venta = venderDelEstante($sesion, $fardo, '2');
    registrarEntrada([[$coca, '17', '12.75']]);
    app(AjustarExistenciaService::class)->ajustar(laTienda(), $coca, '60', elCajero(), 'Conteo semanal');
    cobrador()->anular($venta, elCajero(), 'Devolución del fardo');
    venderDelEstante($sesion, $coca, '9');

    $existencia = existenciaDe($coca);
    $movimientos = MovimientoInventario::query()->where('variante_id', $coca->id)->orderBy('id')->get();

    expect(Dinero::redondear(Dinero::sumar(...$movimientos->pluck('cantidad')->all()), 3))->toBe($existencia->cantidad)
        ->and(Dinero::redondear(Dinero::sumar(...$movimientos->pluck('valor')->all())))->toBe($existencia->valor)
        // Y cada renglón deja escrito el saldo: el kardex se lee de corrido.
        ->and($movimientos->last()?->existencia_resultante)->toBe($existencia->cantidad)
        ->and($movimientos->last()?->valor_resultante)->toBe($existencia->valor);
});

it('el kardex es append-only: la base rechaza editar o borrar un movimiento', function (): void {
    $coca = conInventario('Coca-Cola 600 ml');
    registrarEntrada([[$coca, '10', '10.00']]);

    $movimiento = MovimientoInventario::query()->firstOrFail();

    // Cada intento en su propio savepoint: en Postgres, un error deja la
    // transacción abortada y el segundo intento no llegaría al trigger.
    expect(fn () => DB::transaction(fn () => DB::table('movimientos_inventario')->where('id', $movimiento->id)->update(['cantidad' => 99])))
        ->toThrow(QueryException::class, 'append-only');

    expect(fn () => DB::transaction(fn () => DB::table('movimientos_inventario')->where('id', $movimiento->id)->delete()))
        ->toThrow(QueryException::class, 'append-only');
});

it('lo que no lleva inventario se vende como siempre: sin kardex ni existencia (C1)', function (): void {
    $latte = conInventario('Latte 12 oz', costo: '15.00', precio: '55.00');
    $latte->update(['controla_existencia' => false]);

    $venta = venderDelEstante(turnoAbierto(), $latte, '2');

    expect(MovimientoInventario::query()->count())->toBe(0)
        // La fila en cero con que nace el producto (5-dic-2026) no se movió.
        ->and(Existencia::query()->where('cantidad', '<>', 0)->count())->toBe(0)
        ->and($venta->lineas()->firstOrFail()->costo_unitario)->toBe('15.0000');
});

it('en la cafetería, "lleva inventario" no traba la venta: no hay pantalla de entradas (C1)', function (): void {
    config(['pos.negocio' => 'cafeteria']);
    laTienda()->update(['permitir_existencia_negativa' => false]);

    // El café en grano del demo viene marcado; sin módulo de inventario nunca
    // recibiría existencia, y vender una bolsa quedaría prohibido para siempre.
    $grano = conInventario('Café en grano 1 lb', costo: '90.00', precio: '180.00');

    $venta = venderDelEstante(turnoAbierto(), $grano, '1');

    expect($venta->numero)->toBe('PRINCIPAL-000001')
        ->and(MovimientoInventario::query()->count())->toBe(0);
});
