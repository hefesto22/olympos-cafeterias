<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Enums\TipoMovimiento;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Models\Categoria;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Inventario\RegistrarEntradaService;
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
| CAMBIAR EL COSTO DESDE EXISTENCIAS (15-dic-2026)
|--------------------------------------------------------------------------
| "En existencias que pueda cambiar el costo." Se escribe con ISV en la
| ventana «Actualizar», en la unidad o en la caja; lo que hay se revaloriza
| por el kardex y, lo que tiene ganancia, recalcula su precio.
|
| Golden: 24 NATURAS entraron a L 9.78 sin ISV → valor L 234.72. Costo nuevo
| L 12.65 con ISV = L 11.0000 sin ISV → valor 24 × 11 = L 264.00; el kardex
| deja un movimiento «costo» de cantidad 0 y valor + L 29.28.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    config(['pos.negocios.abarroteria.costo_con_isv' => true]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

/**
 * NATURAS con caja de 12, ganancia 15 %, 24 unidades a L 9.78 sin ISV.
 *
 * @return array{0: Variante, 1: Variante} la unidad y la caja
 */
function ccNaturas(): array
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'NATURAS '.Str::upper(Str::random(4)),
        'slug'             => 'naturas-'.Str::lower(Str::random(6)),
        'activo'           => true,
    ]);

    $unidad = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'nombre_variante'     => 'UNIDAD',
        'precio_venta'        => '13.00',
        'ganancia'            => '15',
        'costo'               => '9.78',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
        'se_vende'            => true,
    ]);

    $caja = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'caja',
        'nombre_variante'     => 'CAJA',
        'precio_venta'        => '155.00',
        'ganancia'            => '15',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
        'se_vende'            => true,
        'variante_base_id'    => $unidad->id,
        'factor_base'         => '12',
    ]);

    app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        // Con ISV: 11.247 / 1.15 = 9.78 sin ISV.
        lineas: [new LineaDeEntrada($unidad->id, '24', '11.247')],
    );

    return [$unidad, $caja];
}

function ccExistencia(Variante $unidad): Existencia
{
    return Existencia::query()->where('variante_id', $unidad->id)->sole();
}

it('el costo se escribe con ISV y revaloriza lo que hay por el kardex, al céntimo', function (): void {
    [$unidad, $caja] = ccNaturas();
    $existencia = ccExistencia($unidad);

    expect($existencia->valor)->toBe('234.72');

    Livewire::test(ListExistencias::class)
        ->mountTableAction('actualizarPrecios', $existencia)
        ->assertTableActionDataSet(['costo.'.$unidad->id => '11.25', 'costo.'.$caja->id => '134.96'])
        ->set('mountedActions.0.data.costo.'.$unidad->id, '12.65')
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $existencia->refresh();
    $movimiento = MovimientoInventario::query()->where('tipo', TipoMovimiento::Costo->value)->sole();

    expect($existencia->costo_promedio)->toBe('11.0000')
        ->and($existencia->valor)->toBe('264.00')
        ->and($existencia->cantidad)->toBe('24.000')
        ->and($movimiento->cantidad)->toBe('0.000')
        ->and($movimiento->valor)->toBe('29.28')
        ->and($movimiento->motivo)->toBe('Costo cambiado desde Existencias')
        ->and($unidad->refresh()->costo)->toBe('11.0000')
        // El valor sigue siendo la suma de su kardex.
        ->and(ccSuma(MovimientoInventario::query()->where('variante_id', $unidad->id)->pluck('valor')->all()))->toBe('264.00');
});

it('con ganancia, el precio de la unidad y de la caja se recalcula al cambiar el costo', function (): void {
    [$unidad, $caja] = ccNaturas();

    Livewire::test(ListExistencias::class)
        ->mountTableAction('actualizarPrecios', ccExistencia($unidad))
        ->set('mountedActions.0.data.costo.'.$unidad->id, '12.65')
        ->assertTableActionDataSet([
            'costo.'.$caja->id    => '151.80',
            'precio.'.$unidad->id => PrecioSugeridoService::precioPara('11.0000', '15', '0.1500'),
            'precio.'.$caja->id   => PrecioSugeridoService::precioPara('132.0000', '15', '0.1500'),
        ])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect((string) $unidad->refresh()->precio_venta)->toBe(PrecioSugeridoService::precioPara('11.0000', '15', '0.1500'))
        ->and((string) $caja->refresh()->precio_venta)->toBe(PrecioSugeridoService::precioPara('132.0000', '15', '0.1500'));
});

it('el costo se puede escribir en la caja: la unidad sale de lo que trae', function (): void {
    [$unidad, $caja] = ccNaturas();

    Livewire::test(ListExistencias::class)
        ->mountTableAction('actualizarPrecios', ccExistencia($unidad))
        ->set('mountedActions.0.data.costo.'.$caja->id, '151.80')
        ->assertTableActionDataSet(['costo.'.$unidad->id => '12.65'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect(ccExistencia($unidad)->costo_promedio)->toBe('11.0000')
        ->and(ccExistencia($unidad)->valor)->toBe('264.00');
});

it('guardar sin tocar el costo no deja movimiento ni lo redondea', function (): void {
    [$unidad] = ccNaturas();

    Livewire::test(ListExistencias::class)
        ->callTableAction('actualizarPrecios', ccExistencia($unidad))
        ->assertHasNoTableActionErrors();

    expect(MovimientoInventario::query()->where('tipo', TipoMovimiento::Costo->value)->count())->toBe(0)
        ->and(ccExistencia($unidad)->costo_promedio)->toBe('9.7800');
});

it('un costo en cero o con letras no se guarda', function (): void {
    [$unidad] = ccNaturas();

    Livewire::test(ListExistencias::class)
        ->mountTableAction('actualizarPrecios', ccExistencia($unidad))
        ->set('mountedActions.0.data.costo.'.$unidad->id, '0')
        ->callMountedTableAction()
        ->assertHasTableActionErrors(['costo.'.$unidad->id]);

    expect(ccExistencia($unidad)->costo_promedio)->toBe('9.7800');
});

it('en Productos el costo se ve pero no se cambia', function (): void {
    [$unidad] = ccNaturas();

    Livewire::test(ListProductos::class)
        ->mountTableAction('actualizarPrecios', $unidad->producto)
        ->assertTableActionDataSet(fn (array $data): bool => ! array_key_exists('costo', $data));
});

it('el kardex no acepta un movimiento de costo con cantidad', function (): void {
    [$unidad] = ccNaturas();

    expect(fn () => DB::table('movimientos_inventario')->insert([
        'tienda_id'                 => laTienda()->id,
        'variante_id'               => $unidad->id,
        'fecha_operacion'           => Carbon::today()->toDateString(),
        'tipo'                      => 'costo',
        'cantidad'                  => '1',
        'costo_unitario'            => '11.0000',
        'valor'                     => '11.00',
        'existencia_resultante'     => '25',
        'valor_resultante'          => '275.00',
        'costo_promedio_resultante' => '11.0000',
        'usuario_id'                => elCajero()->id,
        'motivo'                    => 'x',
        'created_at'                => Carbon::now(),
    ]))->toThrow(QueryException::class);
});

/**
 * @param array<mixed> $valores
 */
function ccSuma(array $valores): string
{
    return Dinero::redondear(Dinero::sumar('0', ...array_map('strval', $valores)));
}
