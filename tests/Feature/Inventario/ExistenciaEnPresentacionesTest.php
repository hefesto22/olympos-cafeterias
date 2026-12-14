<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Models\Categoria;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\EnPresentaciones;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| LA EXISTENCIA POR PRESENTACIÓN (14-dic-2026)
|--------------------------------------------------------------------------
| "Debe de manejarse según qué presentaciones tenga": 290 NATURAS con cajas
| de 12 son «24 cajas · 2 unidades», y al contar se escribe cajas y
| sueltas. La existencia sigue en unidades (§8.2): esto solo la muestra y
| la cuenta como está en el estante.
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
 * @param array<string, string> $presentaciones nombre → cuántas trae
 */
function epProducto(string $nombre, string $hay, array $presentaciones, string $unidad = 'Unidad'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', $unidad)->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(4)),
        'activo'           => true,
    ]);

    $base = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'nombre_variante'     => $unidad,
        'precio_venta'        => '30.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    foreach ($presentaciones as $presentacion => $trae) {
        Variante::create([
            'producto_id'         => $producto->id,
            'sku'                 => Str::upper(Str::random(8)),
            'clave_atributos'     => Str::slug($presentacion),
            'nombre_variante'     => $presentacion,
            'precio_venta'        => '340.00',
            'costo'               => '0',
            'tasa_isv'            => '0.1500',
            'controla_existencia' => true,
            'activo'              => true,
            'variante_base_id'    => $base->id,
            'factor_base'         => $trae,
        ]);
    }

    app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: [new LineaDeEntrada($base->id, $hay, '18.75')],
    );

    return $base;
}

function epExistencia(Variante $base): Existencia
{
    return Existencia::query()->where('variante_id', $base->id)->sole();
}

it('cuenta en las presentaciones que tiene, la más grande primero', function (string $hay, array $presentaciones, string $texto): void {
    $base = epProducto('Naturas '.Str::random(3), $hay, $presentaciones);
    $base->load('presentaciones', 'producto.unidad');

    expect(EnPresentaciones::enTexto(epExistencia($base)->cantidad, EnPresentaciones::de($base, $base->presentaciones), $base->producto->unidad))->toBe($texto);
})->with([
    'cajas y sueltas'    => ['290', ['Caja' => '12'], '24 cajas · 2 unidades'],
    'solo cajas'         => ['288', ['Caja' => '12'], '24 cajas'],
    'una caja'           => ['12', ['Caja' => '12'], '1 caja'],
    'menos que una caja' => ['5', ['Caja' => '12'], '5 unidades'],
    'sin presentaciones' => ['290', [], '290 unidades'],
    'huevo en tres'      => ['49', ['Cartón' => '30', 'Medio cartón' => '15'], '1 cartón · 1 medio cartón · 4 unidades'],
    'medios cartones'    => ['30', ['Medio cartón' => '15'], '2 medios cartones'],
]);

it('el listado muestra «24 cajas · 2 unidades» y el total en unidades', function (): void {
    $base = epProducto('Naturas', '290', ['Caja' => '12']);

    Livewire::test(ListExistencias::class)
        ->assertCanSeeTableRecords([epExistencia($base)])
        ->assertSee('24 cajas · 2 unidades')
        ->assertSee('= 290 unidades')
        ->assertSee('L 340.00');
});

it('al ajustar se cuenta en cajas y sueltas, y el total va al kardex en unidades', function (): void {
    $base = epProducto('Naturas', '290', ['Caja' => '12']);
    $caja = $base->presentaciones()->sole();
    $existencia = epExistencia($base);

    Livewire::test(ListExistencias::class)
        ->mountTableAction('ajustar', $existencia)
        ->assertTableActionDataSet(['cuantas' => [$caja->id => '24'], 'sueltas' => '2'])
        ->setTableActionData(['cuantas' => [$caja->id => '23'], 'sueltas' => '5', 'motivo' => 'Conteo físico'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    // 23 × 12 + 5 = 281.
    expect($existencia->refresh()->cantidad)->toBe('281.000');
});

it('no acepta cajas partidas ni letras', function (): void {
    $base = epProducto('Naturas', '290', ['Caja' => '12']);
    $caja = $base->presentaciones()->sole();

    Livewire::test(ListExistencias::class)
        ->callTableAction('ajustar', epExistencia($base), ['cuantas' => [$caja->id => '2.5'], 'sueltas' => '0', 'motivo' => 'Conteo físico'])
        ->assertHasTableActionErrors(['cuantas.'.$caja->id]);

    expect(epExistencia($base)->cantidad)->toBe('290.000');
});

it('por libra las sueltas llevan decimales: 1 quintal y 12.5 libras', function (): void {
    $base = epProducto('Frijol rojo', '112.5', ['Quintal' => '100', 'Arroba' => '25'], unidad: 'Libra');
    $base->load('presentaciones', 'producto.unidad');

    expect(EnPresentaciones::enTexto('112.5', EnPresentaciones::de($base, $base->presentaciones), $base->producto->unidad))->toBe('1 quintal · 12.5 libras');

    [$quintal, $arroba] = [$base->presentaciones->firstWhere('nombre_variante', 'Quintal'), $base->presentaciones->firstWhere('nombre_variante', 'Arroba')];

    Livewire::test(ListExistencias::class)
        ->callTableAction('ajustar', epExistencia($base), ['cuantas' => [$quintal?->id => '1', $arroba?->id => '0'], 'sueltas' => '10.5', 'motivo' => 'Conteo físico'])
        ->assertHasNoTableActionErrors();

    expect(epExistencia($base)->cantidad)->toBe('110.500');
});
