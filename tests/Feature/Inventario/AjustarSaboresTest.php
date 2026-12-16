<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Enums\TipoMovimiento;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Models\Categoria;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| CONTAR TODOS LOS SABORES DE UNA VEZ (15-dic-2026)
|--------------------------------------------------------------------------
| "Solo hay una caja, o sea 8 unidades para cada una; ahora hay que ir
| presentación por presentación marcando que tiene 8 unidades". Ajustar en
| un sabor abre todos los del producto, con «Igual para todos».
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    config(['pos.negocios.abarroteria.costo_con_isv' => false]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

/**
 * Malteada con sabores, cada uno con su caja de 24 y una caja en existencia.
 *
 * @param list<string> $sabores
 *
 * @return array<string, Variante> sabor → variante base
 */
function asMalteada(array $sabores = ['VAINILLA', 'FRESA', 'CHOCOLATE']): array
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'MALTEADA '.Str::upper(Str::random(4)),
        'slug'             => 'malteada-'.Str::lower(Str::random(6)),
        'activo'           => true,
    ]);

    $bases = [];

    foreach ($sabores as $sabor) {
        $base = Variante::create([
            'producto_id'         => $producto->id,
            'sku'                 => Str::upper(Str::random(8)),
            'clave_atributos'     => Str::slug($sabor),
            'nombre_variante'     => $sabor,
            'precio_venta'        => '12.00',
            'costo'               => '0',
            'tasa_isv'            => '0.0000',
            'controla_existencia' => true,
            'activo'              => true,
        ]);

        Variante::create([
            'producto_id'         => $producto->id,
            'sku'                 => Str::upper(Str::random(8)),
            'clave_atributos'     => Str::slug($sabor).'-caja',
            'nombre_variante'     => $sabor.' · CAJA',
            'precio_venta'        => '286.00',
            'costo'               => '0',
            'tasa_isv'            => '0.0000',
            'controla_existencia' => true,
            'activo'              => true,
            'variante_base_id'    => $base->id,
            'factor_base'         => '24',
        ]);

        app(RegistrarEntradaService::class)->registrar(
            tienda: laTienda(),
            usuario: elCajero(),
            fecha: Carbon::today(),
            lineas: [new LineaDeEntrada($base->id, '24', '10.75')],
        );

        $bases[$sabor] = $base;
    }

    return $bases;
}

function asExistencia(Variante $base): Existencia
{
    return Existencia::query()->where('variante_id', $base->id)->sole();
}

it('ajustar en un sabor trae todos los sabores del producto con lo que dice el sistema', function (): void {
    $bases = asMalteada();
    $datos = [];

    foreach ($bases as $base) {
        $datos[asExistencia($base)->id] = ['cuantas' => [$base->presentaciones()->sole()->id => '1'], 'sueltas' => '0'];
    }

    Livewire::test(ListExistencias::class)
        ->mountTableAction('ajustar', asExistencia($bases['FRESA']))
        ->assertTableActionDataSet(['s' => $datos]);
});

it('«Igual para todos» deja 8 unidades en cada sabor y cada uno va al kardex', function (): void {
    $bases = asMalteada();

    Livewire::test(ListExistencias::class)
        ->mountTableAction('ajustar', asExistencia($bases['VAINILLA']))
        ->setTableActionData(['todos' => ['sueltas' => '8']])
        ->setTableActionData(['motivo' => 'Conteo físico'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    foreach ($bases as $base) {
        expect(asExistencia($base)->cantidad)->toBe('8.000');
    }

    expect(MovimientoInventario::query()->where('tipo', TipoMovimiento::Ajuste->value)->count())->toBe(3);
});

it('cada sabor puede llevar su propio número, y el que cuadra no deja movimiento', function (): void {
    $bases = asMalteada();
    $datos = [];

    foreach ($bases as $sabor => $base) {
        $caja = $base->presentaciones()->sole()->id;
        $datos[asExistencia($base)->id] = match ($sabor) {
            'VAINILLA' => ['cuantas' => [$caja => '1'], 'sueltas' => '0'],
            'FRESA'    => ['cuantas' => [$caja => '0'], 'sueltas' => '5'],
            default    => ['cuantas' => [$caja => '0'], 'sueltas' => '11'],
        };
    }

    Livewire::test(ListExistencias::class)
        ->callTableAction('ajustar', asExistencia($bases['CHOCOLATE']), ['s' => $datos, 'motivo' => 'Conteo físico'])
        ->assertHasNoTableActionErrors();

    expect(asExistencia($bases['VAINILLA'])->cantidad)->toBe('24.000')
        ->and(asExistencia($bases['FRESA'])->cantidad)->toBe('5.000')
        ->and(asExistencia($bases['CHOCOLATE'])->cantidad)->toBe('11.000')
        ->and(MovimientoInventario::query()->where('tipo', TipoMovimiento::Ajuste->value)->count())->toBe(2);
});

it('si un número no se puede leer no ajusta ninguno', function (): void {
    $bases = asMalteada();
    $datos = [];

    foreach ($bases as $sabor => $base) {
        $datos[asExistencia($base)->id] = ['cuantas' => [$base->presentaciones()->sole()->id => '0'], 'sueltas' => $sabor === 'FRESA' ? '-3' : '8'];
    }

    Livewire::test(ListExistencias::class)
        ->callTableAction('ajustar', asExistencia($bases['VAINILLA']), ['s' => $datos, 'motivo' => 'Conteo físico']);

    foreach ($bases as $base) {
        expect(asExistencia($base)->cantidad)->toBe('24.000');
    }
});

it('un producto de un solo sabor sigue con la ventana de siempre', function (): void {
    $bases = asMalteada(['VAINILLA']);
    $base = $bases['VAINILLA'];

    Livewire::test(ListExistencias::class)
        ->mountTableAction('ajustar', asExistencia($base))
        ->assertTableActionDataSet(['cuantas' => [$base->presentaciones()->sole()->id => '1'], 'sueltas' => '0'])
        ->assertTableActionDataSet(fn (array $data): bool => ! array_key_exists('s', $data));
});
