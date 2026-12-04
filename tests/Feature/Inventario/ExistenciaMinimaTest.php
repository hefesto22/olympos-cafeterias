<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Filament\Resources\Existencias\Pages\ListExistencias;
use App\Filament\Widgets\AvisosWidget;
use App\Models\Categoria;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Inventario\AjustarExistenciaService;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
|--------------------------------------------------------------------------
| EXISTENCIA MÍNIMA: AGOTADOS Y POR AGOTARSE (3-dic-2026)
|--------------------------------------------------------------------------
| Lo pidió el supermercado de Cololaca: "alertas de productos agotados o por
| agotarse". Tres estados que no se pisan —por revisar, agotado, por
| agotarse— para que ningún aviso cuente dos veces la misma fila.
*/

/**
 * Un producto del estante con `cuantas` en existencia y, si se da, su mínimo.
 */
function enElEstante(string $nombre, string $cuantas, ?string $minimo = null, bool $activo = true): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(4)),
        'activo'           => $activo,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => '25.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'existencia_minima'   => $minimo,
        'activo'              => true,
    ]);

    // Entra mercadería y se ajusta a lo pedido: así "0" es un agotado de
    // verdad (tuvo y se terminó), no un producto que nunca entró.
    app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: [new LineaDeEntrada($variante->id, '50', '10.00')],
    );

    if ($cuantas !== '50') {
        app(AjustarExistenciaService::class)->ajustar(laTienda(), $variante, $cuantas, elCajero(), 'Conteo físico');
    }

    return $variante;
}

function filaDe(Variante $variante): Existencia
{
    return Existencia::query()->where('variante_id', $variante->id)->sole();
}

/**
 * Ve Existencias pero no edita productos: la encargada de bodega, o la cajera
 * si la dueña le dejó mirar el estante.
 */
function soloMiraElEstante(): User
{
    $usuario = User::factory()->create();
    $usuario->givePermissionTo(Permission::findOrCreate('ViewAny:Existencia', 'web'));

    return $usuario;
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('separa agotados, por agotarse y lo que está bien, sin contar dos veces', function (): void {
    $porAgotarse = enElEstante('Aceite 1 L', '10', minimo: '12');
    $justoEnElMinimo = enElEstante('Arroz 1 lb', '12', minimo: '12');
    $agotado = enElEstante('Azúcar 1 lb', '0', minimo: '12');
    $sobrado = enElEstante('Café 200 g', '30', minimo: '12');
    $sinMinimo = enElEstante('Sal 1 lb', '3');

    expect(Existencia::query()->porAgotarse()->pluck('variante_id')->sort()->values()->all())
        ->toBe(collect([$porAgotarse->id, $justoEnElMinimo->id])->sort()->values()->all())
        ->and(Existencia::query()->agotadas()->pluck('variante_id')->all())->toBe([$agotado->id])
        ->and(filaDe($sobrado)->estaPorAgotarse())->toBeFalse()
        ->and(filaDe($sinMinimo)->estaPorAgotarse())->toBeFalse()
        // El agotado no es además "por agotarse": un aviso por fila.
        ->and(filaDe($agotado)->estaPorAgotarse())->toBeFalse();
});

it('lo que ya no se vende no avisa', function (): void {
    enElEstante('Galleta descontinuada', '0', minimo: '5', activo: false);
    enElEstante('Jugo descontinuado', '2', minimo: '5', activo: false);

    expect(Existencia::query()->agotadas()->count())->toBe(0)
        ->and(Existencia::query()->porAgotarse()->count())->toBe(0);
});

it('lo vendido sin existencia sigue siendo "por revisar", no "agotado"', function (): void {
    $variante = enElEstante('Leche 1 L', '0', minimo: '6');
    filaDe($variante)->update(['revisar' => true]);

    expect(Existencia::query()->agotadas()->count())->toBe(0)
        ->and(Existencia::query()->porRevisar()->count())->toBe(1);
});

it('el escritorio avisa lo agotado primero y lo por agotarse después', function (): void {
    enElEstante('Aceite 1 L', '10', minimo: '12');
    enElEstante('Frijol 1 lb', '4', minimo: '20');
    enElEstante('Azúcar 1 lb', '0', minimo: '12');

    Livewire::test(AvisosWidget::class)
        ->assertSee('1 agotado')
        ->assertSee('2 por agotarse');
});

it('con todo sobre el mínimo, el inventario cuadra', function (): void {
    enElEstante('Café 200 g', '30', minimo: '12');

    Livewire::test(AvisosWidget::class)
        ->assertSee('Cuadra')
        ->assertSee('Nada agotado ni debajo del mínimo');
});

it('el filtro «por agotarse» deja solo lo que hay que pedir', function (): void {
    $porAgotarse = enElEstante('Aceite 1 L', '10', minimo: '12');
    $sobrado = enElEstante('Café 200 g', '30', minimo: '12');

    Livewire::test(ListExistencias::class)
        ->filterTable('por_agotarse')
        ->assertCanSeeTableRecords([filaDe($porAgotarse)])
        ->assertCanNotSeeTableRecords([filaDe($sobrado)]);
});

it('fija el mínimo de un producto desde Existencias, y vacío lo quita', function (): void {
    $variante = enElEstante('Aceite 1 L', '30');

    Livewire::test(ListExistencias::class)
        ->callTableAction('minimo', filaDe($variante), ['minimo' => '12'])
        ->assertHasNoTableActionErrors();

    expect((string) $variante->refresh()->existencia_minima)->toBe('12.000');

    Livewire::test(ListExistencias::class)
        ->callTableAction('minimo', filaDe($variante), ['minimo' => '']);

    expect($variante->refresh()->existencia_minima)->toBeNull();
});

it('fija el mínimo de varios de un jalón', function (): void {
    $uno = enElEstante('Aceite 1 L', '30');
    $otro = enElEstante('Café 200 g', '30');

    Livewire::test(ListExistencias::class)
        ->callTableBulkAction('fijar_minimo', [filaDe($uno), filaDe($otro)], ['minimo' => '6']);

    expect((string) $uno->refresh()->existencia_minima)->toBe('6.000')
        ->and((string) $otro->refresh()->existencia_minima)->toBe('6.000');
});

it('quien solo mira el estante no puede cambiar el mínimo', function (): void {
    $variante = enElEstante('Aceite 1 L', '30');

    $this->actingAs(soloMiraElEstante());

    Livewire::test(ListExistencias::class)
        ->assertTableActionHidden('minimo', filaDe($variante))
        ->assertTableBulkActionHidden('fijar_minimo');
});

it('la base rechaza un mínimo negativo (§9.C4)', function (): void {
    $variante = enElEstante('Aceite 1 L', '30');

    expect(fn () => DB::transaction(fn () => DB::table('variantes')
        ->where('id', $variante->id)
        ->update(['existencia_minima' => '-1'])))
        ->toThrow(QueryException::class, 'variantes_existencia_minima_valida');
});
