<?php

declare(strict_types=1);

use App\Domain\Exceptions\CatalogoException;
use App\Enums\ModoVenta;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\CodigosDeBarraService;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| OTROS CÓDIGOS DEL MISMO PRODUCTO (6-dic-2026)
|--------------------------------------------------------------------------
| "Con Welches actualmente está la presentación de pack de 3 y unidades y
| cada uno trae su código; puede ser que haya botellas que tengan código
| distinto".
|
|   Welches uva · Unidad   0041800301012  (+ 0041800309998, otra etiqueta)
|                 Paquete  0041800301029  (de 3)
|
| La unidad y el paquete son presentaciones, cada una con su código. La
| botella con otra etiqueta es la MISMA unidad: un código más, que vende y
| recibe lo mismo.
*/

const OC_UNIDAD = '0041800301012';
const OC_PAQUETE = '0041800301029';
const OC_OTRA_ETIQUETA = '0041800309998';

function ocValor(string $valor): int
{
    $atributo = Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))
        ->where('nombre', 'Presentación')
        ->firstOrFail();

    return (int) AtributoValor::query()->where('atributo_id', $atributo->id)->where('valor', $valor)->value('id');
}

/**
 * Welches: unidad y paquete de 3, cada uno con su código. Sin existencia
 * controlada, para que la caja no lo frene.
 *
 * @param list<string>|null $otrosDeLaUnidad
 */
function ocWelches(?array $otrosDeLaUnidad = null): Producto
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'WELCHES UVA 300 ML',
        'slug'             => 'welches-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    $unidad = (string) ocValor('Unidad');
    $fila = static fn (string $valor, string $precio, array $extra = []): array => [
        'clave'               => (string) ocValor($valor),
        'valores'             => [ocValor($valor)],
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
        ...$extra,
    ];

    app(GuardarMatrizVariantesService::class)->guardar($producto, [
        $fila('Unidad', '35.00', ['codigo' => OC_UNIDAD, 'base' => null, ...($otrosDeLaUnidad !== null ? ['codigos_extra' => $otrosDeLaUnidad] : [])]),
        $fila('Paquete', '99.00', ['codigo' => OC_PAQUETE, 'base' => $unidad, 'factor_base' => '3']),
    ]);

    return $producto;
}

function ocPresentacion(Producto $producto, string $valor): Variante
{
    return Variante::query()
        ->where('producto_id', $producto->id)
        ->where('clave_atributos', (string) ocValor($valor))
        ->firstOrFail();
}

/**
 * @return Testable<EditProducto>
 */
function ocEditar(Producto $producto): Testable
{
    return Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()]);
}

/**
 * @param Testable<EditProducto> $pantalla
 */
function ocFila(Testable $pantalla, string $nombre): string
{
    foreach ($pantalla->get('data.matriz') as $clave => $fila) {
        if (($fila['nombre'] ?? null) === $nombre) {
            return (string) $clave;
        }
    }

    throw new RuntimeException("No hay fila «{$nombre}» en la matriz.");
}

/**
 * @return array<string, array{variante_id: int, es_principal: bool}>
 */
function ocCodigos(Producto $producto): array
{
    return CodigoBarra::query()
        ->whereHas('variante', fn ($q) => $q->where('producto_id', $producto->id))
        ->orderBy('codigo')
        ->get()
        ->mapWithKeys(fn (CodigoBarra $c): array => [$c->codigo => ['variante_id' => $c->variante_id, 'es_principal' => $c->es_principal]])
        ->all();
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);

    config(['pos.negocio' => 'abarroteria']);
    laTienda()->update(['modo_venta' => ModoVenta::Escaner]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

// ── El formulario ────────────────────────────────────────────────────────

it('la botella con otra etiqueta se agrega debajo del código de la unidad', function (): void {
    $producto = ocWelches();
    $pantalla = ocEditar($producto);
    $unidad = ocFila($pantalla, 'Unidad');

    $pantalla->assertSet('data.otros_codigos', false)
        ->set('data.otros_codigos', true)
        ->set("data.matriz.{$unidad}.codigos_extra", [OC_OTRA_ETIQUETA])
        ->call('save')
        ->assertHasNoFormErrors();

    $u = ocPresentacion($producto, 'Unidad')->id;
    $p = ocPresentacion($producto, 'Paquete')->id;

    expect(ocCodigos($producto))->toBe([
        OC_UNIDAD        => ['variante_id' => $u, 'es_principal' => true],
        OC_PAQUETE       => ['variante_id' => $p, 'es_principal' => true],
        OC_OTRA_ETIQUETA => ['variante_id' => $u, 'es_principal' => false],
    ]);
});

it('al abrirlo, los otros códigos se ven y el interruptor ya está encendido', function (): void {
    $producto = ocWelches([OC_OTRA_ETIQUETA]);
    $pantalla = ocEditar($producto);

    $pantalla->assertSet('data.otros_codigos', true)
        ->assertSet('data.matriz.'.ocFila($pantalla, 'Unidad').'.codigos_extra', [OC_OTRA_ETIQUETA])
        ->assertSet('data.matriz.'.ocFila($pantalla, 'Paquete').'.codigos_extra', [])
        // «Así queda»: el código, y el otro con su «+».
        ->assertSee('+ '.OC_OTRA_ETIQUETA);
});

it('quitar un código de la lista lo borra: ya no escanea', function (): void {
    $producto = ocWelches([OC_OTRA_ETIQUETA]);
    $pantalla = ocEditar($producto);

    $pantalla->set('data.matriz.'.ocFila($pantalla, 'Unidad').'.codigos_extra', [])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(CodigoBarra::query()->where('codigo', OC_OTRA_ETIQUETA)->exists())->toBeFalse()
        ->and(array_keys(ocCodigos($producto)))->toBe([OC_UNIDAD, OC_PAQUETE]);
});

it('cambiar el código de la unidad deja el viejo entre los otros, y sigue escaneando', function (): void {
    $producto = ocWelches();

    ocEditar($producto)
        ->set('data.codigo_producto', OC_OTRA_ETIQUETA)
        ->call('save')
        ->assertHasNoFormErrors();

    $u = ocPresentacion($producto, 'Unidad')->id;

    expect(ocCodigos($producto)[OC_UNIDAD])->toBe(['variante_id' => $u, 'es_principal' => false])
        ->and(ocCodigos($producto)[OC_OTRA_ETIQUETA])->toBe(['variante_id' => $u, 'es_principal' => true]);

    $pantalla = ocEditar($producto);
    $pantalla->assertSet('data.matriz.'.ocFila($pantalla, 'Unidad').'.codigos_extra', [OC_UNIDAD]);
});

it('un otro código que ya es del paquete se rechaza antes de guardar', function (): void {
    $pantalla = ocEditar(ocWelches());
    $unidad = ocFila($pantalla, 'Unidad');

    $pantalla->set("data.matriz.{$unidad}.codigos_extra", [OC_PAQUETE])
        ->call('save')
        ->assertHasFormErrors(["matriz.{$unidad}.codigos_extra"]);
});

it('un otro código de otro producto se rechaza diciendo de cuál', function (): void {
    $otro = ocWelches();
    $otro->update(['nombre' => 'WELCHES MANZANA']);
    CodigoBarra::query()->where('codigo', OC_UNIDAD)->update(['codigo' => '0041800305557']);
    CodigoBarra::query()->where('codigo', OC_PAQUETE)->update(['codigo' => '0041800305564']);

    $pantalla = ocEditar(ocWelches());
    $unidad = ocFila($pantalla, 'Unidad');

    $pantalla->set("data.matriz.{$unidad}.codigos_extra", ['0041800305557'])
        ->call('save')
        ->assertHasFormErrors(["matriz.{$unidad}.codigos_extra"])
        ->assertSee('WELCHES MANZANA');
});

it('el código de una casilla no puede ser uno que está entre los otros', function (): void {
    $producto = ocWelches([OC_OTRA_ETIQUETA]);
    $pantalla = ocEditar($producto);

    $pantalla->set('data.matriz.'.ocFila($pantalla, 'Paquete').'.codigo', OC_OTRA_ETIQUETA)
        ->call('save')
        ->assertHasFormErrors(['matriz.'.ocFila($pantalla, 'Paquete').'.codigo']);
});

// ── La caja y la entrada ─────────────────────────────────────────────────

it('en la caja, la otra etiqueta vende la misma unidad', function (): void {
    turnoAbierto();
    $producto = ocWelches([OC_OTRA_ETIQUETA]);

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', OC_OTRA_ETIQUETA)
        ->assertSet('presentaciones', null)
        ->call('buscar', OC_PAQUETE);

    expect(array_column($caja->get('lineas'), 'variante_id'))
        ->toBe([ocPresentacion($producto, 'Unidad')->id, ocPresentacion($producto, 'Paquete')->id]);
});

it('en la entrada, la otra etiqueta recibe la misma unidad', function (): void {
    $producto = ocWelches([OC_OTRA_ETIQUETA]);

    expect(EntradaForm::porCodigo(OC_OTRA_ETIQUETA))->toBe(ocPresentacion($producto, 'Unidad')->id);
});

// ── El servicio ──────────────────────────────────────────────────────────

it('un código pasa de los otros de la unidad a ser el del paquete en un solo guardado', function (): void {
    $producto = ocWelches([OC_OTRA_ETIQUETA]);
    $unidad = ocPresentacion($producto, 'Unidad');
    $paquete = ocPresentacion($producto, 'Paquete');

    app(CodigosDeBarraService::class)->sincronizar([
        ['variante' => $unidad, 'principal' => OC_UNIDAD, 'extras' => []],
        ['variante' => $paquete, 'principal' => OC_OTRA_ETIQUETA, 'extras' => []],
    ]);

    expect(ocCodigos($producto))->toBe([
        OC_UNIDAD => ['variante_id' => $unidad->id, 'es_principal' => true],
        // El que era del paquete baja a otro de SU presentación: no se borra.
        OC_PAQUETE       => ['variante_id' => $paquete->id, 'es_principal' => false],
        OC_OTRA_ETIQUETA => ['variante_id' => $paquete->id, 'es_principal' => true],
    ]);
});

it('sin la lista de otros códigos, quedan como estaban', function (): void {
    $producto = ocWelches([OC_OTRA_ETIQUETA]);
    $unidad = ocPresentacion($producto, 'Unidad');

    app(CodigosDeBarraService::class)->sincronizar([
        ['variante' => $unidad, 'principal' => OC_UNIDAD, 'extras' => null],
    ]);

    expect(ocCodigos($producto)[OC_OTRA_ETIQUETA])->toBe(['variante_id' => $unidad->id, 'es_principal' => false]);
});

it('el mismo código en los otros de dos presentaciones se rechaza sin escribir nada', function (): void {
    $producto = ocWelches();
    $unidad = (string) ocValor('Unidad');

    $guardar = fn () => app(GuardarMatrizVariantesService::class)->guardar($producto, [
        ['clave' => $unidad, 'valores' => [(int) $unidad], 'precio_venta' => '35.00', 'codigo' => OC_UNIDAD, 'codigos_extra' => [OC_OTRA_ETIQUETA], 'base' => null],
        ['clave' => (string) ocValor('Paquete'), 'valores' => [ocValor('Paquete')], 'precio_venta' => '99.00', 'codigo' => OC_PAQUETE, 'codigos_extra' => [OC_OTRA_ETIQUETA], 'base' => $unidad, 'factor_base' => '3'],
    ]);

    expect($guardar)->toThrow(CatalogoException::class, 'está escrito en dos presentaciones')
        ->and(CodigoBarra::query()->where('codigo', OC_OTRA_ETIQUETA)->exists())->toBeFalse();
});

it('un otro código que repite el principal de su fila no es error: es el mismo', function (): void {
    $producto = ocWelches([OC_UNIDAD, ' '.OC_OTRA_ETIQUETA.' ']);

    expect(array_keys(ocCodigos($producto)))->toBe([OC_UNIDAD, OC_PAQUETE, OC_OTRA_ETIQUETA])
        ->and(ocCodigos($producto)[OC_UNIDAD]['es_principal'])->toBeTrue();
});
