<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\ValueObjects\CodigoBarras;
use App\Enums\ModoVenta;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| ESCENARIO: UNA COMPRA DE SUPERMERCADO (5-dic-2026)
|--------------------------------------------------------------------------
| "Revisá Supermercado La Colonia y registremos productos para ver si
| cubrimos todo". Los departamentos de un súper hondureño, cada uno con su
| forma de venderse, en UNA sola venta:
|
|   Carne molida de res   por libra, pesada         exento    2.35 lb × 85.00
|   Cerveza 355 ml        six pack con su código    18 %      170.00
|   Huevos                cartón de 30, mismo código exento   140.00
|   Champú 375 ml         unidad                    15 %      145.00
|   Banano                por unidad                exento    6 × 3.00
|   Recarga Tigo          sin inventario            exento    50.00
|
|   Exento 407.75 · gravado 15 % 145.00 · gravado 18 % 170.00
|   ISV = 18.91 + 25.93 = 44.84 · TOTAL L 722.75
*/

function smCodigo(string $doce): string
{
    return $doce.CodigoBarras::digitoVerificador($doce);
}

function smValor(string $tipo, string $valor): int
{
    $atributo = Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', $tipo))
        ->where('nombre', 'Presentación')
        ->firstOrFail();

    return (int) AtributoValor::query()->where('atributo_id', $atributo->id)->where('valor', $valor)->value('id');
}

/**
 * Un producto con sus presentaciones, guardado por la misma puerta que el
 * formulario (GuardarMatrizVariantesService).
 *
 * @param list<array{0: string|null, 1: string, 2: string|null, 3: string|null}> $filas
 *                                                                                      [presentación, precio, código, factor si es empaque de la primera]
 */
function smProducto(string $nombre, string $tipo, string $unidad, string $tasa, array $filas, bool $inventario = true): Producto
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', $tipo)->firstOrFail()->id,
        'categoria_id'     => Categoria::query()->value('id'),
        'unidad_id'        => Unidad::where('nombre', $unidad)->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(4)),
        'activo'           => true,
    ]);

    $principal = null;
    $matriz = [];

    foreach ($filas as [$presentacion, $precio, $codigo, $factor]) {
        $valores = $presentacion === null ? [] : [smValor($tipo, $presentacion)];
        $clave = Variante::construirClaveAtributos($valores);
        $principal ??= $clave;

        $matriz[] = [
            'clave'               => $clave,
            'valores'             => $valores,
            'precio_venta'        => $precio,
            'costo'               => '0',
            'tasa_isv'            => $tasa,
            'controla_existencia' => $inventario,
            'activo'              => true,
            'codigo'              => $codigo ?? '',
            'base'                => $factor === null ? null : $principal,
            'factor_base'         => $factor ?? '1',
        ];
    }

    app(GuardarMatrizVariantesService::class)->guardar($producto, $matriz);

    return $producto;
}

function smPrincipal(Producto $producto): Variante
{
    return Variante::query()->where('producto_id', $producto->id)->whereNull('variante_base_id')->firstOrFail();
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

it('una compra de supermercado: peso, six pack, cartón con el mismo código, tres tasas de ISV y una recarga', function (): void {
    $carne = smProducto('Carne molida de res', 'granel', 'Libra', '0.0000', [['Libra', '85.00', smCodigo('020000001001'), null]]);
    $cerveza = smProducto('Cerveza nacional 355 ml', 'abarrote', 'Unidad', '0.1800', [
        ['Unidad', '30.00', smCodigo('742100000101'), null],
        ['Six pack', '170.00', smCodigo('742100000102'), '6'],
    ]);
    $huevos = smProducto('Huevos', 'abarrote', 'Unidad', '0.0000', [
        ['Unidad', '5.00', smCodigo('020000001002'), null],
        // El cartón no trae código propio: usa el del huevo y la caja pregunta.
        ['Cartón', '140.00', null, '30'],
    ]);
    smProducto('Champú 375 ml', 'articulo', 'Unidad', '0.1500', [[null, '145.00', smCodigo('742100000103'), null]]);
    smProducto('Banano', 'articulo', 'Unidad', '0.0000', [[null, '3.00', smCodigo('020000001003'), null]]);
    smProducto('Recarga Tigo L 50', 'articulo', 'Unidad', '0.0000', [[null, '50.00', smCodigo('020000001004'), null]], inventario: false);

    // Lo que llegó: 100 lb de carne, 2 cajas de 24 cervezas, 300 huevos y el resto.
    $champu = Variante::query()->whereHas('producto', fn ($q) => $q->where('nombre', 'Champú 375 ml'))->firstOrFail();
    $banano = Variante::query()->whereHas('producto', fn ($q) => $q->where('nombre', 'Banano'))->firstOrFail();

    app(RegistrarEntradaService::class)->registrar(laTienda(), elCajero(), Carbon::today(), [
        new LineaDeEntrada(smPrincipal($carne)->id, '100', '60.00'),
        new LineaDeEntrada(smPrincipal($cerveza)->id, '48', '22.00'),
        new LineaDeEntrada(smPrincipal($huevos)->id, '300', '3.80'),
        new LineaDeEntrada($champu->id, '12', '110.00'),
        new LineaDeEntrada($banano->id, '100', '1.50'),
    ]);

    turnoAbierto();

    $caja = Livewire::test(PuntoDeVentaPage::class)
        // 2.35 lb pesadas: la cantidad antes del código.
        ->call('buscar', '2.35*'.smCodigo('020000001001'))
        // El six pack trae su código de fábrica: entra directo.
        ->call('buscar', smCodigo('742100000102'))
        ->assertSet('presentaciones', null)
        // Los huevos: el código del huevo pregunta; se elige el cartón.
        ->call('buscar', smCodigo('020000001002'))
        ->call('elegirPresentacion', 1)
        ->call('buscar', smCodigo('742100000103'))
        ->call('buscar', '6*'.smCodigo('020000001003'))
        ->call('buscar', smCodigo('020000001004'));

    expect(array_column($caja->get('lineas'), 'descripcion'))->toBe([
        'Carne molida de res Libra',
        'Cerveza nacional 355 ml Six pack',
        'Huevos Cartón',
        'Champú 375 ml',
        'Banano',
        'Recarga Tigo L 50',
    ]);

    /** @var PuntoDeVentaPage $pagina */
    $pagina = $caja->instance();
    $totales = $pagina->totales();

    // Exento: 199.75 + 140 + 18 + 50 = 407.75. ISV: 145 ÷ 1.15 → 18.91;
    // 170 ÷ 1.18 → 25.93. Total 722.75.
    expect($totales['exento'])->toBe('407.75')
        ->and($totales['isv'])->toBe('44.84')
        ->and($totales['total'])->toBe('722.75');

    $caja->call('abrirCobro')
        ->set('efectivo', '800.00')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    $venta = Venta::query()->sole();
    $existencia = fn (Producto $p): string => (string) Existencia::query()->where('variante_id', smPrincipal($p)->id)->value('cantidad');

    expect((string) $venta->total)->toBe('722.75')
        // Las presentaciones descuentan de la principal: 6 cervezas, 30 huevos.
        ->and($existencia($carne))->toBe('97.650')
        ->and($existencia($cerveza))->toBe('42.000')
        ->and($existencia($huevos))->toBe('270.000');
});

it('todo lo que se vende en un súper: fardo, caja, bolsa, libra, galón y yarda', function (): void {
    // Leche: el litro suelto y el fardo de 12 con su propio código.
    $leche = smProducto('Leche entera 1 L', 'abarrote', 'Unidad', '0.0000', [
        ['Unidad', '32.00', smCodigo('742100000201'), null],
        ['Fardo', '370.00', smCodigo('742100000202'), '12'],
    ]);
    // Harina a granel: la libra y el quintal (el quintal usa el código de la libra).
    $harina = smProducto('Harina de trigo', 'granel', 'Libra', '0.0000', [
        ['Libra', '12.00', smCodigo('020000002001'), null],
        ['Quintal', '1100.00', null, '100'],
    ]);
    // Licor al 18 %: la botella y la caja de 12.
    $ron = smProducto('Ron 750 ml', 'abarrote', 'Unidad', '0.1800', [
        ['Unidad', '260.00', smCodigo('742100000203'), null],
        ['Caja', '2950.00', smCodigo('742100000204'), '12'],
    ]);
    // Pasta: la bolsa de 200 g y el fardo de 20 bolsas.
    $pasta = smProducto('Pasta espagueti 200 g', 'abarrote', 'Unidad', '0.1500', [
        ['Bolsa', '18.00', smCodigo('742100000205'), null],
        ['Fardo', '340.00', smCodigo('742100000206'), '20'],
    ]);
    // Tela por yarda, y el rollo de 50 yardas.
    $tela = smProducto('Tela manta', 'medida', 'Yarda', '0.1500', [
        ['Yarda', '45.00', smCodigo('020000002002'), null],
        ['Rollo', '2000.00', smCodigo('020000002003'), '50'],
    ]);
    // Cloro suelto por galón: se vende medio galón.
    smProducto('Cloro a granel', 'articulo', 'Galón', '0.1500', [[null, '60.00', smCodigo('020000002004'), null]]);
    $cloro = Variante::query()->whereHas('producto', fn ($q) => $q->where('nombre', 'Cloro a granel'))->firstOrFail();

    app(RegistrarEntradaService::class)->registrar(laTienda(), elCajero(), Carbon::today(), [
        new LineaDeEntrada(smPrincipal($leche)->id, '120', '25.00'),
        new LineaDeEntrada(smPrincipal($harina)->id, '500', '8.50'),
        new LineaDeEntrada(smPrincipal($ron)->id, '36', '200.00'),
        new LineaDeEntrada(smPrincipal($pasta)->id, '200', '12.00'),
        new LineaDeEntrada(smPrincipal($tela)->id, '100', '30.00'),
        new LineaDeEntrada($cloro->id, '20', '40.00'),
    ]);

    turnoAbierto();

    $caja = Livewire::test(PuntoDeVentaPage::class)
        ->call('buscar', smCodigo('742100000202'))               // fardo de leche
        ->call('buscar', '3.5*'.smCodigo('020000002001'))         // 3.5 lb de harina
        ->call('elegirPresentacion', 0)
        ->call('buscar', smCodigo('742100000204'))               // caja de ron
        ->call('buscar', '2*'.smCodigo('742100000205'))           // 2 bolsas de pasta
        ->call('buscar', '2.5*'.smCodigo('020000002002'))         // 2.5 yardas de tela
        ->call('buscar', '0.5*'.smCodigo('020000002004'));        // medio galón de cloro

    expect(array_column($caja->get('lineas'), 'descripcion'))->toBe([
        'Leche entera 1 L Fardo',
        'Harina de trigo Libra',
        'Ron 750 ml Caja',
        'Pasta espagueti 200 g Bolsa',
        'Tela manta Yarda',
        'Cloro a granel',
    ])->and(array_column($caja->get('lineas'), 'cantidad'))->toBe(['1.000', '3.500', '1.000', '2.000', '2.500', '0.500']);

    /** @var PuntoDeVentaPage $pagina */
    $pagina = $caja->instance();

    // 370 + 42 + 2,950 + 36 + 112.50 + 30 = L 3,540.50.
    expect($pagina->totales()['total'])->toBe('3540.50');

    $caja->call('abrirCobro')->set('efectivo', '3600.00')->call('cobrar')->assertCount('lineas', 0);

    $existencia = fn (Producto $p): string => (string) Existencia::query()->where('variante_id', smPrincipal($p)->id)->value('cantidad');

    // Cada empaque descuenta de la principal: 12 litros, 12 botellas.
    expect($existencia($leche))->toBe('108.000')
        ->and($existencia($harina))->toBe('496.500')
        ->and($existencia($ron))->toBe('24.000')
        ->and($existencia($pasta))->toBe('198.000')
        ->and($existencia($tela))->toBe('97.500')
        ->and((string) Existencia::query()->where('variante_id', $cloro->id)->value('cantidad'))->toBe('19.500');
});
