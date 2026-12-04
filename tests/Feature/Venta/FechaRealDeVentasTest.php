<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Models\Categoria;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| LAS VENTAS YA COBRADAS PASAN A SU FECHA REAL (14-oct-2026)
|--------------------------------------------------------------------------
| La migración 2026_10_14_130000 corrige lo que se guardó con la regla vieja
| (la fecha la ponía la apertura del turno). Estos tests arman ventas con la
| forma vieja y le corren la corrección.
*/

function articuloConExistencia(): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::query()->firstOrFail()->id,
        'categoria_id'     => Categoria::query()->firstOrFail()->id,
        'unidad_id'        => Unidad::query()->where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'Jabón '.Str::random(4),
        'slug'             => 'jabon-'.Str::lower(Str::random(6)),
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'unidad',
        'nombre_variante'     => 'Unidad',
        'precio_venta'        => '20.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today()->subDays(3),
        lineas: [new LineaDeEntrada($variante->id, '10', '8.00')],
        proveedor: 'Distribuidora',
    );

    return $variante;
}

/**
 * Cobra hoy y la deja como la guardaba la regla vieja: con la fecha de un
 * turno abierto AYER, igual que sus movimientos de kardex.
 */
function ventaConFechaDelTurno(Variante $variante): Venta
{
    $venta = cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [new LineaDeVenta($variante->id, 'Jabón', '1', '20.00', '0.1500', '8.00')],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '20.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $ayer = Carbon::today()->subDay()->toDateString();

    DB::table('ventas')->where('id', $venta->id)->update(['fecha_operacion' => $ayer]);

    DB::statement('ALTER TABLE movimientos_inventario DISABLE TRIGGER movimientos_inventario_append_only');
    DB::table('movimientos_inventario')
        ->where('referencia_type', $venta->getMorphClass())
        ->where('referencia_id', $venta->id)
        ->update(['fecha_operacion' => $ayer]);
    DB::statement('ALTER TABLE movimientos_inventario ENABLE TRIGGER movimientos_inventario_append_only');

    return $venta->refresh();
}

function corregirFechas(): void
{
    $migracion = require database_path('migrations/2026_10_14_130000_ventas_con_fecha_real.php');
    $migracion->corregirDatos();
}

/**
 * @return list<string>
 */
function fechasDelKardexDe(Venta $venta): array
{
    return array_values(MovimientoInventario::query()
        ->where('referencia_type', $venta->getMorphClass())
        ->where('referencia_id', $venta->id)
        ->orderBy('id')
        ->pluck('fecha_operacion')
        ->map(fn (Carbon $f): string => $f->toDateString())
        ->all());
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
});

it('pasa la venta y su salida del kardex al día real del cobro', function (): void {
    $venta = ventaConFechaDelTurno(articuloConExistencia());

    expect($venta->fecha_operacion->toDateString())->toBe(Carbon::today()->subDay()->toDateString());

    corregirFechas();

    expect($venta->refresh()->fecha_operacion->toDateString())->toBe(Carbon::today()->toDateString())
        ->and(fechasDelKardexDe($venta))->toBe([Carbon::today()->toDateString()]);
});

it('la vuelta de una anulación va al día en que se anuló', function (): void {
    $venta = ventaConFechaDelTurno(articuloConExistencia());
    cobrador()->anular($venta, elCajero(), 'Devolvió el producto');

    // La regla vieja también fechaba la vuelta con el turno.
    DB::statement('ALTER TABLE movimientos_inventario DISABLE TRIGGER movimientos_inventario_append_only');
    DB::table('movimientos_inventario')
        ->where('referencia_id', $venta->id)
        ->update(['fecha_operacion' => Carbon::today()->subDay()->toDateString()]);
    DB::statement('ALTER TABLE movimientos_inventario ENABLE TRIGGER movimientos_inventario_append_only');

    corregirFechas();

    expect(fechasDelKardexDe($venta))->toBe([Carbon::today()->toDateString(), Carbon::today()->toDateString()]);
});

it('deja la fecha vieja en la bitácora', function (): void {
    $venta = ventaConFechaDelTurno(articuloConExistencia());

    corregirFechas();

    $bitacora = DB::table('activity_log')
        ->where('subject_type', Venta::class)
        ->where('subject_id', $venta->id)
        ->sole();

    expect(json_decode((string) $bitacora->attribute_changes, true))->toBe([
        'attributes' => ['fecha_operacion' => Carbon::today()->toDateString()],
        'old'        => ['fecha_operacion' => Carbon::today()->subDay()->toDateString()],
    ]);
});

it('no toca ni anota una venta que ya tenía su fecha real', function (): void {
    $venta = cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [new LineaDeVenta(articuloConExistencia()->id, 'Jabón', '1', '20.00', '0.1500', '8.00')],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '20.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    corregirFechas();

    expect($venta->refresh()->fecha_operacion->toDateString())->toBe(Carbon::today()->toDateString())
        ->and(DB::table('activity_log')->where('subject_type', Venta::class)->count())->toBe(0);
});

it('deja el kardex otra vez cerrado: append-only', function (): void {
    $venta = ventaConFechaDelTurno(articuloConExistencia());

    corregirFechas();

    expect(fn () => DB::transaction(fn () => DB::table('movimientos_inventario')
        ->where('referencia_id', $venta->id)
        ->update(['cantidad' => '0'])))
        ->toThrow(QueryException::class, 'append-only');
});

it('la venta de medianoche usa la hora de Honduras, no la de la base', function (): void {
    // 23:30 en Tegucigalpa es 05:30 UTC del día siguiente: tiene que quedar
    // en el día de Honduras.
    $this->travelTo(Carbon::today()->setTime(23, 30));
    $venta = ventaConFechaDelTurno(articuloConExistencia());
    DB::table('ventas')->where('id', $venta->id)->update(['fecha_operacion' => Carbon::today()->subDays(2)->toDateString()]);

    corregirFechas();

    expect($venta->refresh()->fecha_operacion->toDateString())->toBe(Carbon::today()->toDateString());
});
