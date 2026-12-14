<?php

declare(strict_types=1);

use App\Domain\Exceptions\CatalogoException;
use App\Filament\Resources\Productos\Pages\ImportarProductos;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\ImportarProductosService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| LA PRIMERA CARGA DEL CATÁLOGO DESDE EXCEL (11-dic-2026)
|--------------------------------------------------------------------------
| Se baja la plantilla, se llena y se sube. Se ve fila por fila qué entra y
| qué está mal; con un solo error no entra nada. Una categoría que no existe
| y un código que ya está en el catálogo son error (Mauricio, 11-dic-2026).
|
| GOLDEN, a mano (costo con ISV, cierre al lempira, .50 sube):
|   JABÓN AVENA   18.40 × 1.20 = 22.08 → L 22.00 · caja de 48: 1,059.84 → L 1,060.00
|   CAFÉ MOLIDO   96.60 × 1.15 = 111.09 → L 111.00
|   AZÚCAR (ex.)  14.00 × 1.15 = 16.10 → L 16.00 · arroba de 25: 402.50 → L 403.00
|   LECHE (ex.)   31.50 × 1.12 = 35.28 → L 35.00 · fardo de 12: 423.36 → L 423.00
|   Existencia    36 × 18.40 + 12 × 96.60 + 100 × 14.00 = L 3,221.60 con ISV
*/

/**
 * Un Excel como lo llenaría la dueña. Las celdas que son números en PHP se
 * escriben como número, igual que Excel cuando la columna no es texto.
 *
 * @param list<array<string, string|int|float>> $filas
 * @param array<string, string>|null $encabezados
 */
function ipExcel(array $filas, ?array $encabezados = null): string
{
    $libro = new Spreadsheet;
    $hoja = $libro->getActiveSheet()->setTitle('Productos');
    $encabezados ??= ImportarProductosService::columnas();
    $claves = array_keys($encabezados);

    foreach (array_values($encabezados) as $i => $titulo) {
        $hoja->setCellValue(Coordinate::stringFromColumnIndex($i + 1).'1', $titulo);
    }

    foreach ($filas as $n => $fila) {
        foreach ($fila as $clave => $valor) {
            $columna = array_search($clave, $claves, true);

            if ($columna === false) {
                continue;
            }

            $celda = Coordinate::stringFromColumnIndex($columna + 1).($n + 2);

            is_string($valor)
                ? $hoja->setCellValueExplicit($celda, $valor, DataType::TYPE_STRING)
                : $hoja->setCellValue($celda, $valor);
        }
    }

    $ruta = tempnam(sys_get_temp_dir(), 'ip').'.xlsx';
    IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

    return $ruta;
}

/**
 * Las cuatro filas buenas del golden.
 *
 * @return list<array<string, string|int|float>>
 */
function ipBuenas(): array
{
    return [
        ['codigo' => '7422100450017', 'nombre' => 'Jabón de baño avena 120 g', 'categoria' => 'Cuidado personal › Jabón y champú', 'se_vende_por' => 'Unidad', 'presentacion' => 'Caja', 'trae' => 48, 'isv' => '15', 'costo' => 18.40, 'ganancia' => 20, 'existencia' => 36],
        ['codigo' => '7501055300075', 'nombre' => 'Café molido 400 g', 'categoria' => 'Abarrotes › Café y bebidas en polvo', 'isv' => 15, 'costo' => '96.60', 'ganancia' => 15, 'existencia' => 12],
        ['nombre' => 'Azúcar blanca', 'categoria' => 'Granos básicos > Azúcar y sal', 'se_vende_por' => 'Libra', 'presentacion' => 'arroba', 'trae' => 25, 'isv' => 'Exento', 'costo' => 14, 'ganancia' => 15, 'existencia' => 100],
        ['codigo' => '7422000300114', 'nombre' => 'Leche entera 1 L', 'categoria' => 'Leche', 'presentacion' => 'Fardo', 'trae' => 12, 'codigo_presentacion' => '17422000300111', 'isv' => 'exento', 'costo' => 31.5, 'ganancia' => 12],
    ];
}

/**
 * @param list<array<string, string|int|float>> $filas
 *
 * @return array<string, mixed>
 */
function ipRevisar(array $filas): array
{
    return app(ImportarProductosService::class)->revisar(ipExcel($filas));
}

/**
 * @param array<string, mixed> $revision
 *
 * @return array<string, mixed>
 */
function ipFila(array $revision, int $numero): array
{
    foreach ($revision['filas'] as $fila) {
        if ($fila['fila'] === $numero) {
            return $fila;
        }
    }

    throw new RuntimeException("No hay fila {$numero}");
}

function ipExistente(string $nombre, string $codigo): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'           => true,
    ]);

    $variante = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => '25.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    CodigoBarra::create(['variante_id' => $variante->id, 'codigo' => $codigo, 'es_principal' => true]);

    return $variante;
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    laTienda()->update(['mayusculas' => true]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('la plantilla trae las columnas, los códigos como texto y las listas de esta tienda', function (): void {
    $libro = app(ImportarProductosService::class)->plantilla();
    $hoja = $libro->getSheetByName('Productos');

    $encabezados = [];

    foreach (range(1, count(ImportarProductosService::columnas())) as $i) {
        $encabezados[] = $hoja?->getCell(Coordinate::stringFromColumnIndex($i).'1')->getValue();
    }

    expect($encabezados)->toBe(array_values(ImportarProductosService::columnas()))
        ->and($encabezados[11])->toBe('Costo con ISV')
        ->and($encabezados[12])->toBe('Costo con ISV de la presentación')
        ->and($encabezados[2])->toBe('Sabor u olor')
        ->and($hoja?->getStyle('A2')->getNumberFormat()->getFormatCode())->toBe('@')
        ->and($hoja?->getStyle('H500')->getNumberFormat()->getFormatCode())->toBe('@')
        ->and($hoja?->getCell('E2')->getDataValidation()->getFormula1())->toStartWith('Listas!$B')
        ->and($libro->getSheetByName('Instrucciones'))->not->toBeNull();

    $listas = $libro->getSheetByName('Listas');
    $categorias = array_column($listas?->rangeToArray('A2:A80') ?? [], 0);

    expect($categorias)->toContain('Panadería y snacks › Galletas', 'Granos básicos › Azúcar y sal')
        ->and($listas?->getCell('B2')->getValue())->toBe('Unidad')
        ->and($listas?->getCell('B3')->getValue())->toBe('Libra');
});

it('revisa cada fila y calcula el precio vacío con la ganancia (golden)', function (): void {
    $revision = ipRevisar(ipBuenas());

    expect($revision['error'])->toBeNull()
        ->and($revision['total'])->toBe(4)
        ->and($revision['con_error'])->toBe(0)
        ->and($revision['listas'])->toBe(4)
        ->and($revision['con_existencia'])->toBe(3)
        ->and($revision['valor'])->toBe('3221.60');

    $jabon = ipFila($revision, 2);
    $azucar = ipFila($revision, 4);
    $leche = ipFila($revision, 5);

    expect($jabon['ver']['nombre'])->toBe('JABÓN DE BAÑO AVENA 120 G')
        ->and($jabon['ver']['precio'])->toBe('22.00')
        ->and($jabon['ver']['presentacion'])->toBe('Caja de 48')
        ->and($jabon['ver']['precio_presentacion'])->toBe('1,060.00')
        ->and($jabon['calculado'])->toBe(['precio', 'precio_presentacion'])
        ->and($jabon['notas'])->toContain('Precio vacío: se calculó.')
        ->and(ipFila($revision, 3)['ver']['precio'])->toBe('111.00')
        ->and(ipFila($revision, 3)['ver']['se_vende_por'])->toBe('Unidad')
        ->and($azucar['ver']['precio'])->toBe('16.00')
        ->and($azucar['ver']['precio_presentacion'])->toBe('403.00')
        ->and($azucar['ver']['existencia'])->toBe('100 lb')
        ->and($azucar['ver']['isv'])->toBe('Exento')
        ->and($azucar['notas'])->toContain('Sin código: se busca por nombre en caja.')
        ->and($leche['ver']['categoria'])->toBe('Lácteos, huevos y embutidos › Leche')
        ->and($leche['ver']['precio'])->toBe('35.00')
        ->and($leche['ver']['precio_presentacion'])->toBe('423.00');
});

it('marca cada error en su casilla y con su porqué', function (): void {
    ipExistente('GASEOSA COLA 600 ML', '7421000112233');

    $revision = ipRevisar([
        ...ipBuenas(),
        // 6: Excel le comió el cero al UPC.
        ['codigo' => 41800300012, 'nombre' => 'Jugo de manzana 1 L', 'categoria' => 'Jugos', 'costo' => 41.40, 'ganancia' => 15],
        // 7: el UPC de 12 dígitos como texto: se completa.
        ['codigo' => '012000001291', 'nombre' => 'Pepsi lata 355 ml', 'categoria' => 'Gaseosas', 'presentacion' => 'Six pack', 'trae' => 6, 'costo' => 17.25, 'ganancia' => 20],
        // 8: ya está en el catálogo.
        ['codigo' => '7421000112233', 'nombre' => 'Gaseosa cola 600 ml nueva', 'categoria' => 'Gaseosas', 'precio' => 25],
        // 9: categoría que no existe.
        ['codigo' => '7421234500018', 'nombre' => 'Desodorante roll-on 50 ml', 'categoria' => 'Cuidado personal › Desodorantes', 'precio' => 76],
        // 10: existencia sin costo.
        ['codigo' => '7421000187654', 'nombre' => 'Churritos picantes 45 g', 'categoria' => 'Boquitas', 'precio' => 8, 'existencia' => 60],
        // 11 y 12: el mismo código dos veces.
        ['codigo' => '7421000190011', 'nombre' => 'Salsa de tomate 400 g', 'categoria' => 'Condimentos y salsas', 'precio' => 35],
        ['codigo' => '7421000190011', 'nombre' => 'Salsa de tomate 200 g', 'categoria' => 'Condimentos y salsas', 'precio' => 20],
        // 13: el nombre de la fila 3, otra vez.
        ['nombre' => 'CAFÉ MOLIDO 400 G', 'categoria' => 'Abarrotes › Café y bebidas en polvo', 'precio' => 111],
    ]);

    expect($revision['total'])->toBe(12)
        ->and($revision['con_error'])->toBe(8)
        ->and($revision['productos'])->toBe([])
        ->and(ipFila($revision, 6)['mal'])->toBe(['codigo'])
        ->and(ipFila($revision, 6)['errores'][0])->toContain('11 dígitos')
        ->and(ipFila($revision, 7)['errores'])->toBe([])
        ->and(ipFila($revision, 7)['ver']['codigo'])->toBe('0012000001291')
        ->and(ipFila($revision, 7)['notas'])->toContain('Se guarda como 0012000001291.')
        ->and(ipFila($revision, 7)['ver']['precio'])->toBe('21.00')
        ->and(ipFila($revision, 8)['errores'][0])->toContain('Ya está en el catálogo como «GASEOSA COLA 600 ML»')
        ->and(ipFila($revision, 9)['mal'])->toBe(['categoria'])
        ->and(ipFila($revision, 9)['errores'][0])->toBe('No existe esa categoría.')
        ->and(ipFila($revision, 10)['mal'])->toBe(['costo'])
        ->and(ipFila($revision, 10)['errores'][0])->toBe('Trae existencia y no tiene costo.')
        ->and(ipFila($revision, 11)['errores'][0])->toBe('El código se repite en la fila 12.')
        ->and(ipFila($revision, 12)['errores'][0])->toBe('El código se repite en la fila 11.')
        ->and(ipFila($revision, 3)['errores'][0])->toBe('El nombre se repite en la fila 13.')
        ->and(ipFila($revision, 13)['errores'][0])->toBe('El nombre se repite en la fila 3.');
});

it('lee el ISV, la forma de vender y la presentación como los escribe la gente', function (array $fila, ?string $error): void {
    $revision = ipRevisar([['codigo' => '7422999000017', 'nombre' => 'Prueba', 'categoria' => 'Galletas', 'costo' => 10, 'ganancia' => 20, ...$fila]]);
    $errores = ipFila($revision, 2)['errores'];

    $error === null
        ? expect($errores)->toBe([])
        : expect($errores[0] ?? '')->toContain($error);
})->with([
    'ISV 15 %'               => [['isv' => '15 %'], null],
    'ISV 0.15'               => [['isv' => 0.15], null],
    'ISV 18'                 => [['isv' => '18'], null],
    'ISV 12 no existe'       => [['isv' => '12'], 'El ISV es 15, 18 o Exento'],
    'lb es libra'            => [['se_vende_por' => 'lb'], null],
    'unidades'               => [['se_vende_por' => 'UNIDADES'], null],
    'kilo no'                => [['se_vende_por' => 'Kilo'], 'Se vende por Unidad o Libra'],
    'quintal es de libra'    => [['presentacion' => 'Quintal', 'trae' => 100], 'no es una presentación de Unidad'],
    'caja sin trae'          => [['presentacion' => 'Caja'], 'cuántas trae'],
    'trae sin presentación'  => [['trae' => 12], 'Falta la presentación'],
    'costo con letras'       => [['costo' => 'diez'], 'El costo va en lempiras'],
    'existencia de unidad'   => [['existencia' => 2.5], 'va entera'],
    'sin precio ni ganancia' => [['ganancia' => ''], 'Falta el precio'],
    'precio con L y comas'   => [['ganancia' => '', 'precio' => 'L 1,250.00'], null],
]);

it('la categoría por su nombre solo vale si no se repite', function (): void {
    $otra = Categoria::create(['nombre' => 'Galletas', 'slug' => 'galletas-de-perro', 'parent_id' => Categoria::where('slug', 'mascotas')->value('id'), 'activa' => true]);

    $revision = ipRevisar([['nombre' => 'Galleta de perro', 'categoria' => 'Galletas', 'precio' => 30]]);

    expect(ipFila($revision, 2)['errores'][0])->toContain('Hay 2 categorías «Galletas»')
        ->and($otra->exists)->toBeTrue();
});

it('un archivo que no es la plantilla o que viene vacío lo dice', function (): void {
    $sinNombre = app(ImportarProductosService::class)->revisar(ipExcel([['codigo' => '1']], ['codigo' => 'Código', 'precio' => 'Precio']));
    $vacio = ipRevisar([]);

    expect($sinNombre['error'])->toContain('falta la columna «Nombre»')
        ->and($vacio['error'])->toContain('no trae productos');
});

it('importar crea todo y la existencia entra en una entrada CARGA INICIAL (golden)', function (): void {
    $resultado = app(ImportarProductosService::class)->importar(ipExcel(ipBuenas()), laTienda(), elCajero(), 'inventario.xlsx');

    expect($resultado['productos'])->toBe(4)
        ->and($resultado['entrada'])->toBeInstanceOf(Entrada::class);

    /** @var Entrada $entrada */
    $entrada = $resultado['entrada'];

    expect($entrada->documento_proveedor)->toBe('CARGA INICIAL')
        ->and($entrada->notas)->toContain('inventario.xlsx')
        ->and($entrada->lineas()->count())->toBe(3)
        ->and($entrada->total)->toBe('3221.60');

    $jabon = Producto::where('nombre', 'JABÓN DE BAÑO AVENA 120 G')->firstOrFail();
    $unidad = $jabon->variantes()->whereNull('variante_base_id')->firstOrFail();
    $caja = $jabon->variantes()->whereNotNull('variante_base_id')->firstOrFail();

    expect($jabon->ganancia)->toBe('20.00')
        ->and($unidad->precio_venta)->toBe('22.00')
        ->and($unidad->costo)->toBe('16.0000')
        ->and($caja->nombre_variante)->toBe('Caja')
        ->and($caja->factor_base)->toBe('48.000')
        ->and($caja->precio_venta)->toBe('1060.00')
        ->and(CodigoBarra::where('codigo', '7422100450017')->value('variante_id'))->toBe($unidad->id);

    $existencia = Existencia::where('variante_id', $unidad->id)->firstOrFail();

    expect($existencia->cantidad)->toBe('36.000')
        ->and($existencia->costo_promedio)->toBe('16.0000');

    $azucar = Producto::where('nombre', 'AZÚCAR BLANCA')->firstOrFail();
    $libra = $azucar->variantes()->whereNull('variante_base_id')->firstOrFail();

    expect($azucar->unidad->nombre)->toBe('Libra')
        ->and($libra->precio_venta)->toBe('16.00')
        ->and($azucar->variantes()->whereNotNull('variante_base_id')->value('precio_venta'))->toBe('403.00')
        ->and(Existencia::where('variante_id', $libra->id)->value('cantidad'))->toBe('100.000');

    $leche = Producto::where('nombre', 'LECHE ENTERA 1 L')->firstOrFail();

    expect(CodigoBarra::where('codigo', '17422000300111')->value('variante_id'))->toBe($leche->variantes()->whereNotNull('variante_base_id')->value('id'))
        ->and(Existencia::where('variante_id', $leche->variantes()->whereNull('variante_base_id')->value('id'))->value('cantidad'))->toBe('0.000');
});

it('con un error no importa nada', function (): void {
    expect(fn () => app(ImportarProductosService::class)->importar(ipExcel([...ipBuenas(), ['nombre' => 'Sin categoría', 'precio' => 5]]), laTienda(), elCajero(), 'x.xlsx'))
        ->toThrow(CatalogoException::class, 'Hay 1 fila con error');

    expect(Producto::count())->toBe(0)
        ->and(Entrada::count())->toBe(0);
});

it('si alguien cargó un código entre la revisión y el clic, no queda nada a medias', function (): void {
    $ruta = ipExcel(ipBuenas());

    expect(app(ImportarProductosService::class)->revisar($ruta)['con_error'])->toBe(0);

    ipExistente('LECHE DE OTRO', '7422000300114');

    expect(fn () => app(ImportarProductosService::class)->importar($ruta, laTienda(), elCajero(), 'x.xlsx'))
        ->toThrow(CatalogoException::class);

    expect(Producto::count())->toBe(1)
        ->and(Entrada::count())->toBe(0);
});

it('el Excel con los errores trae la columna Errores y las casillas en rojo', function (): void {
    $ruta = ipExcel([...ipBuenas(), ['codigo' => 41800300012, 'nombre' => 'Jugo', 'categoria' => 'Jugos', 'precio' => 48]]);
    $servicio = app(ImportarProductosService::class);
    $hoja = $servicio->conErrores($ruta, $servicio->revisar($ruta)['filas'])->getSheetByName('Productos');

    expect($hoja?->getCell('T1')->getValue())->toBe('Errores')
        ->and($hoja?->getCell('T6')->getValue())->toContain('11 dígitos')
        ->and($hoja?->getCell('T2')->getValue())->toBeNull()
        ->and($hoja?->getStyle('A6')->getFill()->getStartColor()->getRGB())->toBe('FEE2E2');
});

it('la pantalla: sube, muestra la revisión e importa', function (): void {
    $archivo = UploadedFile::fake()->createWithContent('inventario-la-hondurena.xlsx', (string) file_get_contents(ipExcel(ipBuenas())));

    Livewire::test(ImportarProductos::class)
        ->assertSee('La plantilla trae estas columnas')
        ->set('archivo', $archivo)
        ->assertHasNoErrors()
        ->assertSee('JABÓN DE BAÑO AVENA 120 G')
        ->assertSee('Todo listo')
        ->assertSee('Importar 4 productos')
        ->call('importar')
        ->assertRedirect();

    expect(Producto::count())->toBe(4);
});

it('la pantalla con errores abre en «Solo con error» y deja bajar el Excel marcado', function (): void {
    $archivo = UploadedFile::fake()->createWithContent('inventario.xlsx', (string) file_get_contents(ipExcel([...ipBuenas(), ['nombre' => 'Sin categoría', 'precio' => 5]])));

    Livewire::test(ImportarProductos::class)
        ->set('archivo', $archivo)
        ->assertSet('soloErrores', true)
        ->assertSee('Hay 1 fila con error.')
        ->assertSee('Falta la categoría.')
        ->assertDontSee('JABÓN DE BAÑO AVENA 120 G')
        ->call('bajarErrores')
        ->assertFileDownloaded('inventario-con-errores.xlsx')
        ->call('importar');

    expect(Producto::count())->toBe(0);
});

it('sin permiso para crear productos no hay importación', function (): void {
    Permission::findOrCreate('ViewAny:Producto', 'web');
    $rol = Role::findOrCreate('solo-ver-productos', 'web');
    $rol->syncPermissions(['ViewAny:Producto']);
    $usuario = User::factory()->create();
    $usuario->assignRole($rol);
    $this->actingAs($usuario);

    expect(ImportarProductos::canAccess())->toBeFalse();

    $this->actingAs(elCajero());

    expect(ImportarProductos::canAccess())->toBeTrue();

    Livewire::test(ListProductos::class)->assertActionVisible('importar');
});

/*
| SABORES Y COMBOS (11-dic-2026): la malteada Sula y la promoción de champú y
| acondicionador.
|
| GOLDEN, a mano (exento, ganancia 15 %):
|   MALTEADA  10.75 × 1.15 = 12.3625 → L 12.00 · caja de 24: 296.70 → L 297.00
|   COMBO     1,000.00 con ISV × 1.15 = L 1,150.00
*/

/**
 * @return list<array<string, string|int|float>>
 */
function ipMalteadas(): array
{
    $fila = ['nombre' => 'Malteada Sula pajilla 100 ml', 'categoria' => 'Leche', 'presentacion' => 'Caja', 'trae' => 24, 'isv' => 'Exento', 'costo' => 10.75, 'ganancia' => 15, 'existencia' => 32];

    return [
        [...$fila, 'sabor' => 'Vainilla', 'codigo' => '7421000300011', 'codigo_presentacion' => '17421000300018'],
        [...$fila, 'sabor' => 'Fresa', 'codigo' => '7421000300028', 'codigo_presentacion' => '17421000300025'],
        [...$fila, 'sabor' => 'Chocolate', 'codigo' => '7421000300035', 'codigo_presentacion' => '17421000300032', 'existencia' => 30],
    ];
}

/**
 * @return list<array<string, string|int|float>>
 */
function ipPromo(string $trae = '1 Champu 700 ml + 1 Acondicionador 300 ml'): array
{
    return [
        ['nombre' => 'Champu 700 ml', 'categoria' => 'Jabón y champú', 'precio' => 750, 'ganancia' => 15],
        ['nombre' => 'Acondicionador 300 ml', 'categoria' => 'Jabón y champú', 'precio' => 450, 'ganancia' => 15],
        ['codigo' => '7401000000034', 'nombre' => 'Promo champu + acondicionador', 'categoria' => 'Jabón y champú', 'costo' => 1000, 'ganancia' => 15, 'combo' => $trae],
    ];
}

it('los sabores: tres filas con el mismo nombre son UN producto, cada sabor con su código, su caja y su existencia (golden)', function (): void {
    $revision = ipRevisar(ipMalteadas());

    expect($revision['con_error'])->toBe(0)
        ->and($revision['total'])->toBe(3)
        ->and($revision['productos_total'])->toBe(1)
        ->and($revision['productos'])->toHaveCount(1)
        ->and(ipFila($revision, 2)['ver']['sabor'])->toBe('VAINILLA')
        ->and(ipFila($revision, 2)['ver']['precio'])->toBe('12.00')
        ->and(ipFila($revision, 2)['ver']['precio_presentacion'])->toBe('297.00');

    $resultado = app(ImportarProductosService::class)->importar(ipExcel(ipMalteadas()), laTienda(), elCajero(), 'sula.xlsx');

    expect($resultado['productos'])->toBe(1);

    $malteada = Producto::where('nombre', 'MALTEADA SULA PAJILLA 100 ML')->firstOrFail();
    $unidades = $malteada->variantes()->whereNull('variante_base_id')->get();
    $cajas = $malteada->variantes()->whereNotNull('variante_base_id')->get();
    $vainilla = Variante::findOrFail(CodigoBarra::where('codigo', '7421000300011')->value('variante_id'));
    $cajaVainilla = Variante::findOrFail(CodigoBarra::where('codigo', '17421000300018')->value('variante_id'));
    $chocolate = Variante::findOrFail(CodigoBarra::where('codigo', '7421000300035')->value('variante_id'));

    expect($malteada->tipoProducto->slug)->toBe('abarrote')
        ->and($unidades)->toHaveCount(3)
        ->and($cajas)->toHaveCount(3)
        ->and(mb_strtoupper((string) $vainilla->nombre_variante))->toBe('VAINILLA · UNIDAD')
        ->and($vainilla->precio_venta)->toBe('12.00')
        ->and($cajaVainilla->variante_base_id)->toBe($vainilla->id)
        ->and($cajaVainilla->factor_base)->toBe('24.000')
        ->and($cajaVainilla->precio_venta)->toBe('297.00')
        ->and(Existencia::where('variante_id', $vainilla->id)->value('cantidad'))->toBe('32.000')
        ->and(Existencia::where('variante_id', $chocolate->id)->value('cantidad'))->toBe('30.000')
        ->and(Existencia::where('variante_id', $vainilla->id)->value('costo_promedio'))->toBe('10.7500');
});

it('los sabores van iguales: una caja distinta o un sabor repetido se marcan', function (): void {
    $filas = ipMalteadas();
    $filas[1]['trae'] = 12;
    $filas[2]['sabor'] = 'vainilla';

    $revision = ipRevisar($filas);

    expect(ipFila($revision, 3)['mal'])->toBe(['trae'])
        ->and(ipFila($revision, 3)['errores'][0])->toContain('No dice lo mismo que la fila 2 en «Trae»')
        ->and(ipFila($revision, 4)['errores'][0])->toBe('El sabor se repite en la fila 2.')
        ->and(ipFila($revision, 2)['errores'])->toBe([]);
});

it('el mismo nombre con una fila sin sabor es un nombre repetido, y por libra no hay sabores', function (): void {
    $filas = ipMalteadas();
    $filas[2]['sabor'] = '';

    $revision = ipRevisar([...$filas, ['nombre' => 'Frijol rojo', 'sabor' => 'Seda', 'categoria' => 'Frijoles', 'se_vende_por' => 'Libra', 'precio' => 18]]);

    expect(ipFila($revision, 4)['errores'][0])->toBe('El nombre se repite en la fila 2.')
        ->and(ipFila($revision, 5)['mal'])->toBe(['sabor'])
        ->and(ipFila($revision, 5)['errores'][0])->toBe('Lo que se vende por Libra no lleva sabores.');
});

it('el combo: trae productos del archivo y no lleva existencia propia (golden)', function (): void {
    $revision = ipRevisar(ipPromo());
    $combo = ipFila($revision, 4);

    expect($revision['con_error'])->toBe(0)
        ->and($combo['ver']['se_vende_por'])->toBe('Combo')
        ->and($combo['ver']['combo'])->toBe('1 CHAMPU 700 ML + 1 ACONDICIONADOR 300 ML')
        ->and($combo['ver']['precio'])->toBe('1,150.00');

    app(ImportarProductosService::class)->importar(ipExcel(ipPromo()), laTienda(), elCajero(), 'promo.xlsx');

    $promo = Producto::where('nombre', 'PROMO CHAMPU + ACONDICIONADOR')->firstOrFail();
    $variante = $promo->variantes()->sole();
    $champu = Producto::where('nombre', 'CHAMPU 700 ML')->firstOrFail()->variantes()->sole();
    $acondicionador = Producto::where('nombre', 'ACONDICIONADOR 300 ML')->firstOrFail()->variantes()->sole();

    expect($promo->tipoProducto->es_surtido)->toBeTrue()
        ->and($variante->controla_existencia)->toBeFalse()
        ->and($variante->precio_venta)->toBe('1150.00')
        ->and(CodigoBarra::where('codigo', '7401000000034')->value('variante_id'))->toBe($variante->id)
        ->and($variante->componentes()->pluck('cantidad', 'componente_id')->all())->toEqual([$champu->id => '1.000', $acondicionador->id => '1.000'])
        ->and($champu->precio_venta)->toBe('750.00')
        ->and($acondicionador->precio_venta)->toBe('450.00');
});

it('el combo puede traer un sabor y lo que ya está en el catálogo', function (): void {
    $gaseosa = ipExistente('GASEOSA COLA 600 ML', '7421000112233');

    app(ImportarProductosService::class)->importar(ipExcel([
        ...ipMalteadas(),
        ['nombre' => 'Combo merienda', 'categoria' => 'Leche', 'precio' => 40, 'combo' => '2 x Malteada Sula pajilla 100 ml · Fresa + 1 Gaseosa cola 600 ml'],
    ]), laTienda(), elCajero(), 'x.xlsx');

    $fresa = Variante::findOrFail(CodigoBarra::where('codigo', '7421000300028')->value('variante_id'));
    $combo = Producto::where('nombre', 'COMBO MERIENDA')->firstOrFail()->variantes()->sole();

    expect($combo->componentes()->pluck('cantidad', 'componente_id')->all())->toEqual([$fresa->id => '2.000', $gaseosa->id => '1.000']);
});

it('lo que no se entiende del combo se marca', function (string $trae, array $extra, string $error): void {
    $filas = ipPromo($trae);
    $filas[2] = [...$filas[2], ...$extra];
    $revision = ipRevisar([...ipMalteadas(), ...$filas]);
    $combo = $revision['filas'][array_key_last($revision['filas'])];

    expect(implode(' ', $combo['errores']))->toContain($error);
})->with([
    'no existe'          => ['1 Champu 700 ml + 1 Peine', [], '«Peine» no está en el archivo ni en el catálogo'],
    'sabor sin decir'    => ['1 Champu 700 ml + 1 Malteada Sula pajilla 100 ml', [], 'tiene sabores: escribí cuál'],
    'sabor que no tiene' => ['1 Malteada Sula pajilla 100 ml · Mora', [], 'no tiene el sabor «mora»'],
    'con existencia'     => ['1 Champu 700 ml', ['existencia' => 5], 'Un combo no lleva existencia propia'],
    'con presentación'   => ['1 Champu 700 ml', ['presentacion' => 'Caja', 'trae' => 6], 'Un combo no lleva presentación'],
    'sin nada'           => [' + ', [], 'Escribí qué trae así'],
]);

// ── La ganancia de la presentación y los avisos de precio (14-dic-2026) ──
//
// "La unidad al 15, el paquete de 3 al 12": el paquete de promoción lleva su
// propia ganancia. GOLDEN a mano (costo de la unidad con ISV, ISV 15 %):
//   costo   30.00 ÷ 1.15 = 26.0870 sin ISV
//   unidad  26.0870 × 1.15 × 1.15 = 34.50 → L 35.00
//   paquete 26.0870 × 3 × 1.12 × 1.15 = 100.80 → L 101.00 (al 15 % serían L 104.00)

it('GOLDEN · el paquete de 3 con su propia ganancia: la unidad al 15, el paquete al 12', function (): void {
    $fila = ['codigo' => '7422999000031', 'nombre' => 'Jabón Protex 110 g', 'categoria' => 'Jabón y champú', 'presentacion' => 'Paquete', 'trae' => 3, 'costo' => 30, 'ganancia' => 15, 'ganancia_presentacion' => 12];
    $revision = ipRevisar([$fila]);
    $vista = ipFila($revision, 2);

    expect($revision['con_error'])->toBe(0)
        ->and($vista['ver']['precio'])->toBe('35.00')
        ->and($vista['ver']['precio_presentacion'])->toBe('101.00')
        ->and($vista['ver']['ganancia_presentacion'])->toBe('12 %')
        ->and($vista['avisos'])->toBe([]);

    app(ImportarProductosService::class)->importar(ipExcel([$fila]), laTienda(), elCajero(), 'protex.xlsx');

    $paquete = Variante::query()->whereNotNull('variante_base_id')->whereHas('producto', fn ($q) => $q->where('nombre', 'JABÓN PROTEX 110 G'))->firstOrFail();

    expect($paquete->ganancia)->toBe('12.00')
        ->and($paquete->precio_venta)->toBe('101.00')
        ->and($paquete->producto->ganancia)->toBe('15.00');
});

it('la ganancia de la presentación sin presentación, o con letras, es error', function (array $fila, string $columna): void {
    $vista = ipFila(ipRevisar([['nombre' => 'Prueba', 'categoria' => 'Galletas', 'costo' => 10, 'ganancia' => 20, ...$fila]]), 2);

    expect($vista['mal'])->toContain($columna);
})->with([
    'sin presentación' => [['ganancia_presentacion' => 12], 'presentacion'],
    'con letras'       => [['presentacion' => 'Paquete', 'trae' => 3, 'ganancia_presentacion' => 'doce'], 'ganancia_presentacion'],
]);

it('avisa sin frenar: con pérdida y el paquete más caro que sueltas', function (): void {
    // Costo 30.00 con ISV; precio escrito 25.00. Paquete de 3 a 120.00 > 3 × 25.
    $revision = ipRevisar([['nombre' => 'Jabón Protex 110 g', 'categoria' => 'Jabón y champú', 'presentacion' => 'Paquete', 'trae' => 3, 'costo' => 30, 'precio' => 25, 'precio_presentacion' => 120]]);
    $vista = ipFila($revision, 2);

    expect($vista['errores'])->toBe([])
        ->and($vista['avisos'])->toBe([
            'Se vende con pérdida: a L 25.00 y cuesta L 30.00 con ISV.',
            'Paquete de 3 a L 120.00 sale más caro que 3 sueltas (L 75.00).',
        ])
        ->and($revision['con_aviso'])->toBe(1)
        ->and($revision['productos'])->toHaveCount(1);
});

it('un nombre del catálogo con otra tilde o en minúscula es el mismo: dice cuál es', function (): void {
    ipExistente('CHÍCHARO', '7422999000048');

    $vista = ipFila(ipRevisar([['nombre' => 'chicharo', 'categoria' => 'Galletas', 'precio' => 46]]), 2);

    expect($vista['errores'])->toContain('Ya hay un producto que se llama «CHÍCHARO» en el catálogo.');
});

// ── Lo del producto nuevo en la plantilla (14-dic-2026) ─────────────────
//
// "La plantilla debe llevar para que maneje esos casos": el costo del fardo
// como en la factura, la caja que solo se compra, en qué llega, el huevo con
// tres presentaciones, el producto sin precio y el combo por tamaño.
// GOLDEN a mano (costo con ISV, ISV 15 %, cierre al lempira):
//   fardo 331.20 ÷ 24 = 13.80 con ISV → 12.00 sin ISV
//   unidad 12.00 × 1.15 × 1.15 = 15.87 → L 16.00
//   fardo  288.00 × 1.15 × 1.15 = 380.88 → L 381.00
//   huevo (exento) cartón 95 ÷ 30 = 3.1667 · medio cartón 3.1667 × 15 = 47.5005

/**
 * @param array<string, string|int|float> $extra
 *
 * @return array<string, string|int|float>
 */
function ipCoca(array $extra = []): array
{
    return ['codigo' => '7421000660011', 'nombre' => 'Coca Cola 600 ml', 'categoria' => 'Gaseosas', 'presentacion' => 'Fardo', 'trae' => 24, 'costo_presentacion' => 331.20, 'ganancia' => 15, ...$extra];
}

/**
 * @return list<array<string, string|int|float>>
 */
function ipHuevo(): array
{
    return [
        ['nombre' => 'Huevo', 'categoria' => 'Huevos', 'isv' => 'Exento', 'precio' => 4, 'presentacion' => 'Cartón', 'trae' => 30, 'costo_presentacion' => 95, 'precio_presentacion' => 115],
        ['nombre' => 'Huevo', 'presentacion' => 'Medio cartón', 'trae' => 15, 'precio_presentacion' => 58],
    ];
}

function ipPresentacion(Producto $producto, string $nombre): Variante
{
    return $producto->variantes()->where('nombre_variante', $nombre)->firstOrFail();
}

it('GOLDEN · el costo del fardo como en la factura: el de la unidad sale solo y se compra el fardo', function (): void {
    $revision = ipRevisar([ipCoca()]);
    $vista = ipFila($revision, 2);

    expect($revision['con_error'])->toBe(0)
        ->and($vista['ver']['costo'])->toBe('13.80')
        ->and($vista['calculado'])->toContain('costo', 'precio', 'precio_presentacion')
        ->and($vista['notas'])->toContain('Costo de la unidad: 331.20 ÷ 24.')
        ->and($vista['ver']['precio'])->toBe('16.00')
        ->and($vista['ver']['precio_presentacion'])->toBe('381.00')
        ->and($vista['ver']['se_compra_por'])->toBe('Llega en fardo');

    app(ImportarProductosService::class)->importar(ipExcel([ipCoca()]), laTienda(), elCajero(), 'coca.xlsx');

    $coca = Producto::where('nombre', 'COCA COLA 600 ML')->firstOrFail();
    $unidad = $coca->variantes()->whereNull('variante_base_id')->sole();
    $fardo = $coca->variantes()->whereNotNull('variante_base_id')->sole();

    expect($unidad->costo)->toBe('12.0000')
        ->and($unidad->se_vende)->toBeTrue()
        ->and($unidad->se_compra)->toBeFalse()
        ->and($fardo->precio_venta)->toBe('381.00')
        ->and($fardo->se_vende)->toBeTrue()
        ->and($fardo->se_compra)->toBeTrue();
});

it('se compra por la unidad o las dos, y con los dos costos que no dan lo mismo avisa', function (): void {
    $revision = ipRevisar([
        ipCoca(['se_compra_por' => 'Unidad']),
        ipCoca(['codigo' => '7421000660028', 'nombre' => 'Fanta 600 ml', 'se_compra_por' => 'Las dos', 'costo' => 14]),
        ['nombre' => 'Pan molido', 'categoria' => 'Leche', 'precio' => 20, 'se_compra_por' => 'Fardo'],
        ['nombre' => 'Pan dulce', 'categoria' => 'Leche', 'precio' => 20, 'presentacion' => 'Bolsa', 'trae' => 6, 'precio_presentacion' => 110, 'se_compra_por' => 'Camión'],
    ]);

    expect(ipFila($revision, 2)['ver']['se_compra_por'])->toBe('Llega por unidad')
        ->and(ipFila($revision, 3)['ver']['se_compra_por'])->toBe('Llega de las dos formas')
        ->and(ipFila($revision, 3)['ver']['costo'])->toBe('14.00')
        ->and(ipFila($revision, 3)['avisos'])->toContain('El costo de la unidad por 24 no da el de la presentación: se usa el de la unidad.')
        ->and(ipFila($revision, 4)['errores'])->toBe(['Se compra por Unidad, Presentación o Las dos.'])
        ->and(ipFila($revision, 5)['mal'])->toBe(['se_compra_por']);

    $sinPresentacion = ipRevisar([['nombre' => 'Pan molido', 'categoria' => 'Leche', 'precio' => 20, 'se_compra_por' => 'Presentación']]);

    expect(ipFila($sinPresentacion, 2)['errores'])->toBe(['Sin presentación se compra por la unidad.']);

    app(ImportarProductosService::class)->importar(ipExcel([ipCoca(['se_compra_por' => 'Las dos'])]), laTienda(), elCajero(), 'coca.xlsx');

    expect(Producto::where('nombre', 'COCA COLA 600 ML')->firstOrFail()->variantes()->pluck('se_compra')->all())->toBe([true, true]);
});

it('la caja que solo se compra: no lleva precio, no sale en caja, y con precio es error', function (): void {
    $chicles = ['codigo' => '7421000770017', 'nombre' => 'Chicle menta', 'categoria' => 'Leche', 'precio' => 2.5, 'presentacion' => 'Caja', 'trae' => 50, 'costo_presentacion' => 90, 'se_vende_presentacion' => 'No'];
    $revision = ipRevisar([$chicles, [...$chicles, 'codigo' => '7421000770024', 'nombre' => 'Chicle fresa', 'precio_presentacion' => 100], [...$chicles, 'codigo' => '7421000770031', 'nombre' => 'Chicle uva', 'se_vende_presentacion' => 'Talvez']]);

    expect(ipFila($revision, 2)['errores'])->toBe([])
        ->and(ipFila($revision, 2)['ver']['se_vende_presentacion'])->toBe('solo se compra')
        ->and(ipFila($revision, 2)['ver']['costo'])->toBe('1.80')
        ->and(ipFila($revision, 3)['errores'])->toBe(['Dice que Caja no se vende: dejá vacío su precio.'])
        ->and(ipFila($revision, 4)['errores'])->toContain('Escribí Sí o No.');

    app(ImportarProductosService::class)->importar(ipExcel([$chicles]), laTienda(), elCajero(), 'chicles.xlsx');

    $caja = Producto::where('nombre', 'CHICLE MENTA')->firstOrFail()->variantes()->whereNotNull('variante_base_id')->sole();

    expect($caja->se_vende)->toBeFalse()
        ->and($caja->se_compra)->toBeTrue()
        ->and($caja->precio_venta)->toBe('0.00')
        ->and($caja->factor_base)->toBe('50.000');
});

it('GOLDEN · el huevo con tres presentaciones: otra fila con el mismo nombre', function (): void {
    $revision = ipRevisar(ipHuevo());

    expect($revision['con_error'])->toBe(0)
        ->and($revision['productos_total'])->toBe(1)
        ->and(ipFila($revision, 2)['ver']['costo'])->toBe('3.1667')
        ->and(ipFila($revision, 3)['notas'])->toContain('Otra presentación del producto de la fila 2.')
        ->and(ipFila($revision, 3)['ver']['presentacion'])->toBe('Medio cartón de 15');

    app(ImportarProductosService::class)->importar(ipExcel(ipHuevo()), laTienda(), elCajero(), 'huevo.xlsx');

    $huevo = Producto::where('nombre', 'HUEVO')->firstOrFail();
    $medio = ipPresentacion($huevo, 'Medio cartón');
    $carton = ipPresentacion($huevo, 'Cartón');

    expect($huevo->variantes()->count())->toBe(3)
        ->and($medio->precio_venta)->toBe('58.00')
        ->and($medio->costo)->toBe('47.5005')
        ->and($medio->factor_base)->toBe('15.000')
        ->and($medio->se_compra)->toBeFalse()
        ->and($carton->precio_venta)->toBe('115.00')
        ->and($carton->se_compra)->toBeTrue();
});

it('el costo de la unidad puede venir de la fila de otra presentación, y una presentación repetida se marca', function (): void {
    $revision = ipRevisar([
        ['nombre' => 'Huevo', 'categoria' => 'Huevos', 'isv' => 'Exento', 'precio' => 4],
        ['nombre' => 'Huevo', 'presentacion' => 'Cartón', 'trae' => 30, 'costo_presentacion' => 95, 'precio_presentacion' => 115, 'se_compra_por' => 'Presentación'],
        ['nombre' => 'Huevo', 'presentacion' => 'Cartón', 'trae' => 30, 'precio_presentacion' => 110],
        ['nombre' => 'Huevo', 'presentacion' => 'Medio cartón', 'trae' => 15, 'categoria' => 'Leche', 'precio_presentacion' => 58],
    ]);

    expect(ipFila($revision, 2)['ver']['costo'])->toBe('3.1667')
        ->and(ipFila($revision, 2)['notas'])->toContain('Costo de la unidad: 95.00 ÷ 30 (fila 3).')
        ->and(ipFila($revision, 3)['ver']['se_compra_por'])->toBe('También llega así')
        ->and(ipFila($revision, 4)['errores'])->toBe(['La presentación se repite en la fila 3.'])
        ->and(ipFila($revision, 5)['errores'])->toBe(['«Categoría» va en la fila 2: acá dejalo vacío.']);
});

it('sin costo pero con ganancia se importa sin precio: la caja no lo vende hasta la primera entrada', function (): void {
    $fila = ['codigo' => '7421000880013', 'nombre' => 'Galleta María', 'categoria' => 'Leche', 'ganancia' => 20, 'presentacion' => 'Paquete', 'trae' => 6];
    $revision = ipRevisar([$fila]);

    expect(ipFila($revision, 2)['errores'])->toBe([])
        ->and(ipFila($revision, 2)['notas'])->toContain('Sin precio: se lo pone la primera entrada con la ganancia.', 'Paquete sin precio: se lo pone la primera entrada.');

    app(ImportarProductosService::class)->importar(ipExcel([$fila]), laTienda(), elCajero(), 'galleta.xlsx');

    expect(Producto::where('nombre', 'GALLETA MARÍA')->firstOrFail()->variantes()->pluck('precio_venta')->all())->toBe(['0.00', '0.00']);
});

it('el combo con los ml de cada uno: el costo se reparte por tamaño', function (): void {
    $revision = ipRevisar(ipPromo());

    expect(ipFila($revision, 4)['notas'])->toContain('Al recibirlo, el costo se reparte por tamaño: 700 y 300.');

    app(ImportarProductosService::class)->importar(ipExcel(ipPromo()), laTienda(), elCajero(), 'promo.xlsx');

    $combo = Producto::where('nombre', 'PROMO CHAMPU + ACONDICIONADOR')->firstOrFail()->variantes()->sole();

    expect($combo->componentes()->orderBy('medida', 'desc')->pluck('medida')->all())->toBe(['700.000', '300.000']);

    $mezclado = ipRevisar(ipPromo('1 Champu 700 ml + 1 Acondicionador (2 kg)'));

    expect(implode(' ', ipFila($mezclado, 4)['notas']))->not->toContain('por tamaño');
});
