<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Catalogo\ProductoNuevo;
use App\Domain\Catalogo\SaborNuevo;
use App\Domain\Exceptions\CatalogoException;
use App\Domain\Inventario\CostoDeEntrada;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\ValueObjects\CodigoBarras;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Entrada;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\AvisosDePrecio;
use App\Support\Cantidad;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use App\Support\Mayusculas;
use App\Support\NombreDeProducto;
use App\Support\NumeroEscrito;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * LA PRIMERA CARGA DEL CATÁLOGO DESDE EXCEL (11-dic-2026).
 *
 * Mauricio: "¿no crees que es demasiado trabajo registrar todo uno por uno?".
 * Se baja la plantilla, se llena y se sube. Antes de guardar se ve fila por
 * fila qué entra y qué está mal, y **si hay un solo error no se importa
 * nada** (§15: una importación parcial de precios es peor que ninguna).
 *
 * Decisiones de Mauricio (11-dic-2026):
 *   · una categoría que no existe es ERROR, no se crea sola: un error de dedo
 *     llenaría el catálogo de categorías repetidas;
 *   · un código que ya está en el catálogo es ERROR: la importación es para
 *     productos nuevos; lo que ya existe se cambia en el producto;
 *   · los SABORES van una fila por sabor con el mismo nombre (la malteada de
 *     vainilla, fresa y chocolate), y el COMBO dice qué trae en «Combo de»:
 *     «1 CHAMPU 700 ML + 1 ACONDICIONADOR 300 ML».
 *
 * Los códigos son texto (§9.F4): la plantilla trae esas columnas como texto,
 * y uno de 11 dígitos se avisa porque es el UPC al que Excel le comió el
 * cero. Cada producto sale por AltaDeProductoService, igual que el producto
 * nuevo de la entrada; la existencia entra en UNA entrada «CARGA INICIAL» al
 * costo de cada fila, así el kardex la cuenta y se puede anular entera.
 *
 * @phpstan-type Forma array{tipo: int, unidad: int, base: int, empaques: array<string, int>, decimales: bool, sabor: ?int}
 * @phpstan-type Parte array{cantidad: string, nombre: string, sabor: string}
 * @phpstan-type Vista array{fila: int, ver: array<string, string>, calculado: list<string>, mal: list<string>, errores: list<string>, notas: list<string>, avisos: list<string>}
 * @phpstan-type Datos array{nombre: string, sabor: string, categoria: ?int, vende_por: ?string, forma: ?Forma, tasa: ?string, ganancia: ?string, costo: ?string, costo_base: ?string, precio: ?string, codigo: ?string, empaque: ?string, trae: ?string, codigo_empaque: ?string, precio_empaque: ?string, ganancia_empaque: ?string, existencia: ?string, partes: list<Parte>, textos: array<string, string>}
 * @phpstan-type Leida array{vista: Vista, datos: Datos}
 */
final class ImportarProductosService
{
    public const MAXIMO_DE_FILAS = 5000;

    /** Filas de la plantilla con listas desplegables. */
    private const FILAS_DE_PLANTILLA = 2000;

    public function __construct(
        private readonly AltaDeProductoService $alta,
        private readonly RegistrarEntradaService $entradas,
    ) {}

    /**
     * Las columnas de la plantilla, en orden: clave → encabezado.
     *
     * @return array<string, string>
     */
    public static function columnas(): array
    {
        return [
            'codigo'              => 'Código',
            'nombre'              => 'Nombre',
            'sabor'               => 'Sabor',
            'categoria'           => 'Categoría',
            'se_vende_por'        => 'Se vende por',
            'presentacion'        => 'Presentación',
            'trae'                => 'Trae',
            'codigo_presentacion' => 'Código de la presentación',
            'isv'                 => 'ISV',
            'costo'               => CostoConIsv::etiqueta(),
            'ganancia'            => 'Ganancia %',
            'precio'              => 'Precio',
            'precio_presentacion' => 'Precio de la presentación',
            // 14-dic-2026: "la unidad al 15, el paquete de 3 al 12".
            'ganancia_presentacion' => 'Ganancia de la presentación %',
            'existencia'            => 'Existencia',
            'combo'                 => 'Combo de',
        ];
    }

    /**
     * La letra de la columna en la plantilla: «A» para el código.
     */
    public static function letra(string $clave): string
    {
        $indice = array_search($clave, array_keys(self::columnas()), true);

        return Coordinate::stringFromColumnIndex(($indice === false ? 0 : $indice) + 1);
    }

    // ── Revisar ──────────────────────────────────────────────────────────

    /**
     * Lee el archivo y revisa cada fila sin escribir nada.
     *
     * `filas` es lo que se ve en la tabla; `productos`, lo que se crearía
     * (vacío si hay un solo error): un producto por nombre, con sus sabores.
     *
     * @return array{
     *     error: ?string,
     *     filas: list<array{fila: int, ver: array<string, string>, calculado: list<string>, mal: list<string>, errores: list<string>, notas: list<string>, avisos: list<string>}>,
     *     productos: list<array{filas: list<int>, producto: ProductoNuevo, existencias: list<array{sabor: string, existencia: string, costo: string}>, partes: list<array{cantidad: string, nombre: string, sabor: string}>}>,
     *     total: int,
     *     productos_total: int,
     *     listas: int,
     *     con_error: int,
     *     con_aviso: int,
     *     con_existencia: int,
     *     valor: string,
     * }
     */
    public function revisar(string $ruta): array
    {
        $vacio = ['error' => null, 'filas' => [], 'productos' => [], 'total' => 0, 'productos_total' => 0, 'listas' => 0, 'con_error' => 0, 'con_aviso' => 0, 'con_existencia' => 0, 'valor' => '0.00'];

        try {
            $hoja = self::hojaDeProductos(IOFactory::load($ruta));
        } catch (Throwable) {
            return [...$vacio, 'error' => 'No se pudo leer el archivo. Subí el Excel de la plantilla (.xlsx).'];
        }

        $columnas = self::encabezados($hoja);

        if (! isset($columnas['nombre'])) {
            return [...$vacio, 'error' => 'No es la plantilla: falta la columna «Nombre». Bajá la plantilla y copiá ahí tus productos.'];
        }

        $crudas = self::filasDe($hoja, $columnas);

        if ($crudas === []) {
            return [...$vacio, 'error' => 'El archivo no trae productos: llená la plantilla desde la fila 2.'];
        }

        if (count($crudas) > self::MAXIMO_DE_FILAS) {
            return [...$vacio, 'error' => 'El archivo trae '.count($crudas).' productos; el máximo por archivo es '.self::MAXIMO_DE_FILAS.'. Partilo en dos.'];
        }

        $contexto = $this->contexto($crudas);
        $leidas = [];

        foreach ($crudas as $numero => $celdas) {
            $leidas[$numero] = $this->leerFila($numero, $celdas, $contexto);
        }

        [$grupos, $marcas] = $this->revisarGrupos($leidas);

        foreach ([...$marcas, ...$this->revisarCombos($leidas, $grupos)] as [$n, $clave, $mensaje]) {
            $leida = $leidas[$n];
            $leida['vista'] = self::conMarca($leida['vista'], $clave, $mensaje);
            $leidas[$n] = $leida;
        }

        $filas = array_values(array_map(static fn (array $l): array => $l['vista'], $leidas));
        $conError = count(array_filter($filas, static fn (array $f): bool => $f['errores'] !== []));
        $valor = '0';
        $conExistencia = 0;

        foreach ($leidas as $leida) {
            if ($leida['datos']['existencia'] !== null) {
                $conExistencia++;
                // Lo mismo que dirá la entrada: cada línea redondeada al centavo.
                $valor = Dinero::sumar($valor, CostoDeEntrada::importe($leida['datos']['existencia'], $leida['datos']['costo'] ?? '0', '0'));
            }
        }

        return [
            'error'     => null,
            'filas'     => $filas,
            'productos' => $conError === 0 ? $this->armar($leidas, $grupos) : [],
            'total'     => count($filas),
            // Los sabores son filas del mismo producto.
            'productos_total' => count($grupos),
            'listas'          => count($filas) - $conError,
            'con_error'       => $conError,
            'con_aviso'       => count(array_filter($filas, static fn (array $f): bool => $f['avisos'] !== [])),
            'con_existencia'  => $conExistencia,
            'valor'           => Dinero::redondear($valor),
        ];
    }

    // ── Importar ─────────────────────────────────────────────────────────

    /**
     * Crea todos los productos y su existencia inicial, todo o nada. Se
     * vuelve a revisar el archivo: entre la vista previa y el clic alguien
     * pudo haber cargado uno de esos códigos. Los combos van al final: lo que
     * traen tiene que existir primero.
     *
     * @return array{productos: int, entrada: ?Entrada}
     */
    public function importar(string $ruta, Tienda $tienda, User $usuario, string $archivo): array
    {
        $revision = $this->revisar($ruta);

        if ($revision['error'] !== null) {
            throw CatalogoException::altaInvalida($revision['error']);
        }

        if ($revision['con_error'] > 0) {
            throw CatalogoException::altaInvalida($revision['con_error'] === 1
                ? 'Hay 1 fila con error: no se importó nada.'
                : "Hay {$revision['con_error']} filas con error: no se importó nada.");
        }

        // Mil productos son mil altas: más que los 30 s de una petición.
        @set_time_limit(600);

        return DB::transaction(function () use ($revision, $tienda, $usuario, $archivo): array {
            $lineas = [];
            $combos = array_filter($revision['productos'], static fn (array $p): bool => $p['partes'] !== []);
            $sueltos = array_filter($revision['productos'], static fn (array $p): bool => $p['partes'] === []);

            foreach ($sueltos as $entrada) {
                $producto = $this->crear($entrada['producto'], $entrada['filas']);

                foreach ($entrada['existencias'] as $existencia) {
                    $lineas[] = new LineaDeEntrada($this->baseDe($producto, $existencia['sabor'])->id, $existencia['existencia'], $existencia['costo']);
                }
            }

            foreach ($combos as $entrada) {
                $partes = [];

                foreach ($entrada['partes'] as $parte) {
                    $producto = NombreDeProducto::encontrar($parte['nombre']) ?? throw CatalogoException::altaInvalida("«{$parte['nombre']}» no está en el catálogo.");
                    $partes[] = ['variante_id' => $this->baseDe($producto, $parte['sabor'])->id, 'cantidad' => $parte['cantidad']];
                }

                $datos = $entrada['producto'];

                $this->crear(new ProductoNuevo(
                    nombre: $datos->nombre,
                    categoriaId: $datos->categoriaId,
                    seVendePor: $datos->seVendePor,
                    tasaIsv: $datos->tasaIsv,
                    ganancia: $datos->ganancia,
                    precio: $datos->precio,
                    codigo: $datos->codigo,
                    combo: $partes,
                ), $entrada['filas']);
            }

            $entrada = $lineas === [] ? null : $this->entradas->registrar(
                tienda: $tienda,
                usuario: $usuario,
                fecha: Carbon::today(),
                lineas: $lineas,
                documentoProveedor: 'CARGA INICIAL',
                notas: Str::limit("Carga inicial desde Excel: {$archivo}", 250),
            );

            return ['productos' => count($revision['productos']), 'entrada' => $entrada];
        });
    }

    /**
     * @param list<int> $filas
     */
    private function crear(ProductoNuevo $datos, array $filas): Producto
    {
        try {
            return $this->alta->crear($datos);
        } catch (CatalogoException $e) {
            throw CatalogoException::altaInvalida((count($filas) === 1 ? 'Fila ' : 'Filas ').implode(', ', $filas).": {$e->getMessage()}");
        }
    }

    /**
     * Donde entra la existencia: la unidad del producto, o la del sabor.
     */
    private function baseDe(Producto $producto, string $sabor): Variante
    {
        if ($sabor === '') {
            return $this->alta->presentacionesDe($producto)[0];
        }

        $base = $this->alta->basesPorSabor($producto)[mb_strtolower($sabor)] ?? null;

        if (! $base instanceof Variante) {
            throw CatalogoException::altaInvalida("«{$producto->nombre}» no tiene el sabor «{$sabor}».");
        }

        return $base;
    }

    // ── La plantilla ─────────────────────────────────────────────────────

    /**
     * La plantilla vacía: la hoja «Productos» con sus encabezados, los
     * códigos como texto y listas para elegir; «Listas» con las categorías y
     * presentaciones de esta tienda; «Instrucciones» con qué va en cada
     * columna.
     */
    public function plantilla(): Spreadsheet
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet()->setTitle('Productos');
        $columnas = self::columnas();
        $ultima = self::letra((string) array_key_last($columnas));
        $filas = self::FILAS_DE_PLANTILLA + 1;

        foreach (array_keys($columnas) as $clave) {
            $letra = self::letra($clave);
            $hoja->setCellValue("{$letra}1", $columnas[$clave]);
            $hoja->getColumnDimension($letra)->setWidth(match ($clave) {
                'nombre', 'categoria', 'combo'  => 34,
                'codigo', 'codigo_presentacion' => 18,
                default                         => 14,
            });
        }

        $hoja->getStyle("A1:{$ultima}1")->getFont()->setBold(true);
        $hoja->getStyle("A1:{$ultima}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEF3C7');
        $hoja->freezePane('A2');

        // §9.F4: los códigos como texto, para que Excel no se coma el cero.
        foreach (['codigo', 'codigo_presentacion'] as $clave) {
            $letra = self::letra($clave);
            $hoja->getStyle("{$letra}2:{$letra}{$filas}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        }

        $listas = $libro->createSheet()->setTitle('Listas');
        $formas = $this->alta->formas();
        $categorias = self::categorias();
        $empaques = [];

        foreach ($formas as $forma) {
            $empaques = [...$empaques, ...array_keys($forma['empaques'])];
        }

        $empaques = array_values(array_unique(array_map(strval(...), $empaques)));

        $this->columnaDeLista($listas, 'A', 'Categorías', array_keys($categorias['por_ruta_texto']));
        $this->columnaDeLista($listas, 'B', 'Se vende por', array_map(strval(...), array_keys($formas)));
        $this->columnaDeLista($listas, 'C', 'Presentaciones', $empaques);
        $this->columnaDeLista($listas, 'D', 'ISV', ['15', '18', 'Exento']);

        $rango = static fn (string $clave): string => self::letra($clave).'2:'.self::letra($clave).$filas;

        $this->lista($hoja, $rango('categoria'), 'Listas!$A$2:$A$'.max(2, count($categorias['por_ruta_texto']) + 1), DataValidation::STYLE_WARNING, 'Elegí una categoría de la lista.');
        $this->lista($hoja, $rango('se_vende_por'), 'Listas!$B$2:$B$'.(count($formas) + 1), DataValidation::STYLE_STOP, 'Se vende por '.$this->alta->listaDeFormas().'.');
        $this->lista($hoja, $rango('presentacion'), 'Listas!$C$2:$C$'.(count($empaques) + 1), DataValidation::STYLE_WARNING, 'Elegí una presentación de la lista.');
        $this->lista($hoja, $rango('isv'), '"15,18,Exento"', DataValidation::STYLE_STOP, 'El ISV es 15, 18 o Exento.');

        $this->instrucciones($libro->createSheet()->setTitle('Instrucciones'));
        $libro->setActiveSheetIndex(0);

        return $libro;
    }

    /**
     * El mismo Excel que se subió, con una columna «Errores» y las casillas
     * malas en rojo: se corrige ahí y se vuelve a subir.
     *
     * @param list<array{fila: int, mal: list<string>, errores: list<string>}> $filas
     */
    public function conErrores(string $ruta, array $filas): Spreadsheet
    {
        $libro = IOFactory::load($ruta);
        $hoja = self::hojaDeProductos($libro);
        $columnas = self::encabezados($hoja);
        $siguiente = Coordinate::columnIndexFromString($hoja->getHighestDataColumn(1)) + 1;
        $letra = Coordinate::stringFromColumnIndex($siguiente);

        $hoja->setCellValue("{$letra}1", 'Errores');
        $hoja->getStyle("{$letra}1")->getFont()->setBold(true);
        $hoja->getColumnDimension($letra)->setWidth(60);

        foreach ($filas as $fila) {
            if ($fila['errores'] === []) {
                continue;
            }

            $hoja->setCellValue("{$letra}{$fila['fila']}", implode(' · ', $fila['errores']));
            $hoja->getStyle("{$letra}{$fila['fila']}")->getFont()->getColor()->setRGB('B91C1C');

            foreach ($fila['mal'] as $clave) {
                if (isset($columnas[$clave])) {
                    $hoja->getStyle(Coordinate::stringFromColumnIndex($columnas[$clave]).$fila['fila'])
                        ->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('FEE2E2');
                }
            }
        }

        return $libro;
    }

    // ── Lectura ──────────────────────────────────────────────────────────

    private static function hojaDeProductos(Spreadsheet $libro): Worksheet
    {
        return $libro->getSheetByName('Productos') ?? $libro->getSheet(0);
    }

    /**
     * Qué columna es cada cosa, por el encabezado y no por la posición: si
     * alguien movió o borró una columna, igual se entiende.
     *
     * @return array<string, int> clave → número de columna
     */
    private static function encabezados(Worksheet $hoja): array
    {
        $columnas = [];
        $ultima = Coordinate::columnIndexFromString($hoja->getHighestDataColumn(1));

        for ($i = 1; $i <= $ultima; $i++) {
            $clave = self::claveDeEncabezado(self::texto($hoja->getCell(Coordinate::stringFromColumnIndex($i).'1')));

            if ($clave !== null && ! isset($columnas[$clave])) {
                $columnas[$clave] = $i;
            }
        }

        return $columnas;
    }

    private static function claveDeEncabezado(string $titulo): ?string
    {
        $t = self::normal((string) preg_replace('/\(.*?\)/', '', $titulo));

        return match (true) {
            $t === ''                                                                                              => null,
            str_starts_with($t, 'codigo') && str_contains($t, 'presentacion')                                      => 'codigo_presentacion',
            str_starts_with($t, 'codigo')                                                                          => 'codigo',
            str_starts_with($t, 'nombre')                                                                          => 'nombre',
            str_starts_with($t, 'sabor') || str_starts_with($t, 'variedad')                                        => 'sabor',
            str_starts_with($t, 'categoria')                                                                       => 'categoria',
            str_starts_with($t, 'se vende') || $t === 'unidad'                                                     => 'se_vende_por',
            str_starts_with($t, 'precio') && str_contains($t, 'presentacion')                                      => 'precio_presentacion',
            str_starts_with($t, 'precio')                                                                          => 'precio',
            str_starts_with($t, 'presentacion') || $t === 'empaque'                                                => 'presentacion',
            str_starts_with($t, 'trae')                                                                            => 'trae',
            str_starts_with($t, 'isv')                                                                             => 'isv',
            str_starts_with($t, 'costo')                                                                           => 'costo',
            (str_starts_with($t, 'ganancia') || str_starts_with($t, 'margen')) && str_contains($t, 'presentacion') => 'ganancia_presentacion',
            str_starts_with($t, 'ganancia') || str_starts_with($t, 'margen')                                       => 'ganancia',
            str_starts_with($t, 'existencia') || str_starts_with($t, 'cantidad')                                   => 'existencia',
            str_starts_with($t, 'combo')                                                                           => 'combo',
            default                                                                                                => null,
        };
    }

    /**
     * Las filas con algo escrito, por número de fila de Excel. Cada celda
     * guarda el texto y si venía como número: un código numérico perdió sus
     * ceros de adelante.
     *
     * @param array<string, int> $columnas
     *
     * @return array<int, array<string, array{texto: string, numero: bool}>>
     */
    private static function filasDe(Worksheet $hoja, array $columnas): array
    {
        $filas = [];
        $ultima = $hoja->getHighestDataRow();

        for ($fila = 2; $fila <= $ultima; $fila++) {
            $celdas = [];
            $algo = false;

            foreach (array_keys(self::columnas()) as $clave) {
                if (! isset($columnas[$clave])) {
                    $celdas[$clave] = ['texto' => '', 'numero' => false];

                    continue;
                }

                $celda = $hoja->getCell(Coordinate::stringFromColumnIndex($columnas[$clave]).$fila);
                $valor = self::valorCrudo($celda);
                $celdas[$clave] = [
                    'texto'  => is_float($valor) ? NumeroEscrito::deFlotante($valor) : trim((string) $valor),
                    'numero' => is_float($valor) || is_int($valor),
                ];
                $algo = $algo || $celdas[$clave]['texto'] !== '';
            }

            if ($algo) {
                $filas[$fila] = $celdas;
            }
        }

        return $filas;
    }

    private static function valorCrudo(Cell $celda): float|int|string
    {
        try {
            $valor = $celda->getCalculatedValue();
        } catch (Throwable) {
            $valor = $celda->getValue();
        }

        return match (true) {
            $valor instanceof RichText       => $valor->getPlainText(),
            is_float($valor), is_int($valor) => $valor,
            is_bool($valor)                  => $valor ? '1' : '0',
            is_scalar($valor)                => (string) $valor,
            default                          => '',
        };
    }

    private static function texto(Cell $celda): string
    {
        $valor = self::valorCrudo($celda);

        return is_float($valor) ? NumeroEscrito::deFlotante($valor) : trim((string) $valor);
    }

    // ── Lo que se consulta una vez ───────────────────────────────────────

    /**
     * Lo que se consulta una sola vez para todo el archivo: categorías,
     * formas de vender, y qué códigos y nombres ya están en el catálogo o se
     * repiten en el archivo.
     *
     * @param array<int, array<string, array{texto: string, numero: bool}>> $crudas
     *
     * @return array{categorias: array{por_ruta: array<string, array{id: int, nombre: string}>, por_nombre: array<string, list<array{id: int, nombre: string}>>, por_ruta_texto: array<string, int>}, formas: array<string, array{tipo: int, unidad: int, base: int, empaques: array<string, int>, decimales: bool, sabor: ?int}>, alias: array<string, string>, abreviaturas: array<string, string>, codigos_en_catalogo: array<string, string>, nombres_en_catalogo: array<string, string>, codigos_en_archivo: array<string, list<int>>}
     */
    private function contexto(array $crudas): array
    {
        $formas = $this->alta->formas();
        $alias = [];
        $abreviaturas = [];

        foreach ($formas as $nombre => $forma) {
            $unidad = Unidad::query()->find($forma['unidad'], ['nombre', 'abreviatura']);
            $nombreNormal = self::normal($nombre);
            $abreviaturas[$nombre] = (string) ($unidad->abreviatura ?? '');

            foreach ([$nombreNormal, $nombreNormal.'s', $nombreNormal.'es', self::normal((string) ($unidad->abreviatura ?? ''))] as $variante) {
                if ($variante !== '') {
                    $alias[$variante] = $nombre;
                }
            }
        }

        $codigos = [];
        $nombres = [];

        foreach ($crudas as $numero => $celdas) {
            foreach (['codigo', 'codigo_presentacion'] as $clave) {
                $codigo = CodigoBarras::normalizar($celdas[$clave]['texto']);

                // El mismo código para la unidad y su caja es uno solo.
                if ($codigo !== '' && ($clave === 'codigo' || $celdas['presentacion']['texto'] !== '') && ! in_array($numero, $codigos[$codigo] ?? [], true)) {
                    $codigos[$codigo][] = $numero;
                }
            }

            $nombre = NombreDeProducto::clave($celdas['nombre']['texto']);

            if ($nombre !== '') {
                $nombres[$nombre] = true;
            }
        }

        $enCatalogo = [];

        foreach (array_chunk(array_map(strval(...), array_keys($codigos)), 500) as $lote) {
            foreach (CodigoBarra::query()->whereIn('codigo', $lote)->with('variante.producto:id,nombre')->get() as $codigo) {
                $enCatalogo[$codigo->codigo] = $codigo->variante->producto->nombre ?? 'otro producto';
            }
        }

        $nombresEnCatalogo = [];

        foreach (array_chunk(array_map(strval(...), array_keys($nombres)), 500) as $lote) {
            foreach (Producto::query()->whereIn(DB::raw(NombreDeProducto::EXPRESION), $lote)->pluck('nombre') as $nombre) {
                $nombresEnCatalogo[NombreDeProducto::clave((string) $nombre)] = (string) $nombre;
            }
        }

        return [
            'categorias'          => self::categorias(),
            'formas'              => $formas,
            'alias'               => $alias,
            'abreviaturas'        => $abreviaturas,
            'codigos_en_catalogo' => $enCatalogo,
            'nombres_en_catalogo' => $nombresEnCatalogo,
            'codigos_en_archivo'  => $codigos,
        ];
    }

    // ── Cada fila ────────────────────────────────────────────────────────

    /**
     * Lo que dice la fila, ya leído, y lo que se ve de ella en la tabla.
     *
     * @param array<string, array{texto: string, numero: bool}> $celdas
     * @param array{categorias: array{por_ruta: array<string, array{id: int, nombre: string}>, por_nombre: array<string, list<array{id: int, nombre: string}>>, por_ruta_texto: array<string, int>}, formas: array<string, array{tipo: int, unidad: int, base: int, empaques: array<string, int>, decimales: bool, sabor: ?int}>, alias: array<string, string>, abreviaturas: array<string, string>, codigos_en_catalogo: array<string, string>, nombres_en_catalogo: array<string, string>, codigos_en_archivo: array<string, list<int>>} $contexto
     *
     * @return Leida
     */
    private function leerFila(int $numero, array $celdas, array $contexto): array
    {
        $vista = [
            'fila'      => $numero,
            'ver'       => array_map(static fn (array $c): string => $c['texto'], $celdas),
            'calculado' => [],
            'mal'       => [],
            'errores'   => [],
            'notas'     => [],
            'avisos'    => [],
        ];
        $marcar = static function (string $clave, string $mensaje) use (&$vista): void {
            $vista['errores'][] = $mensaje;
            $vista['mal'][] = $clave;
        };
        $esCombo = $celdas['combo']['texto'] !== '';

        // El nombre y el sabor.
        $nombre = AltaDeProductoService::nombreLimpio($celdas['nombre']['texto']);
        $sabor = AltaDeProductoService::nombreLimpio($celdas['sabor']['texto']);
        $vista['ver']['nombre'] = (string) Mayusculas::aplicar($nombre);
        $vista['ver']['sabor'] = (string) Mayusculas::aplicar($sabor);

        if ($nombre === '') {
            $marcar('nombre', 'Falta el nombre.');
        } elseif (isset($contexto['nombres_en_catalogo'][NombreDeProducto::clave($nombre)])) {
            $marcar('nombre', "Ya hay un producto que se llama «{$contexto['nombres_en_catalogo'][NombreDeProducto::clave($nombre)]}» en el catálogo.");
        }

        // La categoría.
        $categoria = $this->categoriaDe($celdas['categoria']['texto'], $contexto['categorias']);

        if (is_array($categoria)) {
            $vista['ver']['categoria'] = $categoria['nombre'];
        } else {
            $marcar('categoria', $categoria);
        }

        // Cómo se vende. Un combo, como la unidad: descuenta de lo que trae.
        $vendePor = $celdas['se_vende_por']['texto'] === '' || $esCombo
            ? (string) array_key_first($contexto['formas'])
            : ($contexto['alias'][self::normal($celdas['se_vende_por']['texto'])] ?? null);
        $forma = $vendePor !== null ? ($contexto['formas'][$vendePor] ?? null) : null;

        if ($forma === null) {
            $marcar('se_vende_por', 'Se vende por '.$this->alta->listaDeFormas().'.');
        } else {
            $vista['ver']['se_vende_por'] = $esCombo ? 'Combo' : (string) $vendePor;
        }

        if ($sabor !== '' && $forma !== null && $forma['sabor'] === null) {
            $marcar('sabor', "Lo que se vende por {$vendePor} no lleva sabores.");
        }

        // El código.
        [$codigo, $problemaDeCodigo, $notaDeCodigo] = self::leerCodigo($celdas['codigo']);

        if ($problemaDeCodigo !== null) {
            $marcar('codigo', $problemaDeCodigo);
        } elseif ($codigo !== null) {
            $vista['ver']['codigo'] = $codigo;
            $repetido = $this->codigoRepetido($codigo, $numero, $contexto);

            if ($repetido !== null) {
                $marcar('codigo', $repetido);
            } elseif ($notaDeCodigo !== null) {
                $vista['notas'][] = $notaDeCodigo;
            }
        } elseif (! $esCombo) {
            $vista['notas'][] = 'Sin código: se busca por nombre en caja.';
        }

        // El ISV.
        $tasa = self::tasaDe($celdas['isv']['texto']);

        if ($tasa === null) {
            $marcar('isv', 'El ISV es 15, 18 o Exento.');
        } else {
            $vista['ver']['isv'] = Dinero::esCero($tasa) ? 'Exento' : rtrim(rtrim(Dinero::redondear(Dinero::multiplicar($tasa, '100')), '0'), '.').' %';
        }

        // Los números.
        $costo = self::numero($celdas['costo']['texto'], 'costo', 'El costo va en lempiras.', $marcar);
        $ganancia = self::numero($celdas['ganancia']['texto'], 'ganancia', 'La ganancia va en número: 20 para 20 %.', $marcar);
        $gananciaEmpaque = self::numero($celdas['ganancia_presentacion']['texto'], 'ganancia_presentacion', 'La ganancia de la presentación va en número: 12 para 12 %.', $marcar);
        $precio = self::numero($celdas['precio']['texto'], 'precio', 'El precio va en lempiras.', $marcar);
        $existencia = self::numero($celdas['existencia']['texto'], 'existencia', 'La existencia va en número.', $marcar);

        if ($precio !== null && Dinero::comparar($precio, '0') <= 0) {
            $marcar('precio', 'El precio tiene que ser mayor que cero.');
            $precio = null;
        }

        if ($costo !== null) {
            $vista['ver']['costo'] = self::monto($costo);
        }

        if ($ganancia !== null) {
            $vista['ver']['ganancia'] = Cantidad::formatear($ganancia).' %';
        }

        if ($existencia !== null && Dinero::esCero($existencia)) {
            $existencia = null;
        }

        if ($existencia !== null && $forma !== null && ! $forma['decimales'] && Cantidad::tieneDecimales($existencia)) {
            $marcar('existencia', 'La existencia de lo que se vende por unidad va entera.');
        }

        if ($existencia !== null && ! $esCombo && ($costo === null || Dinero::esCero($costo))) {
            $marcar('costo', 'Trae existencia y no tiene costo.');
        }

        if ($existencia !== null && $vendePor !== null) {
            $abreviatura = $forma !== null && $forma['decimales'] ? ($contexto['abreviaturas'][$vendePor] ?? '') : '';
            $vista['ver']['existencia'] = trim(Cantidad::formatear($existencia).' '.$abreviatura);
        }

        $costoBase = $costo !== null && $tasa !== null ? CostoConIsv::paraGuardar($costo, $tasa) : null;
        $puedeCalcular = $costoBase !== null && ! Dinero::esCero($costoBase) && $ganancia !== null && $tasa !== null;

        // El precio: el escrito, o el que dan el costo y la ganancia.
        if ($precio === null && ! in_array('precio', $vista['mal'], true)) {
            if ($puedeCalcular) {
                $precio = $this->alta->sugeridos($costoBase, $ganancia, $tasa)['precio'];
                $vista['calculado'][] = 'precio';
                $vista['notas'][] = 'Precio vacío: se calculó.';
            } else {
                $marcar('precio', 'Falta el precio (o el costo y la ganancia para calcularlo).');
            }
        }

        if ($precio !== null) {
            $vista['ver']['precio'] = self::monto($precio);
        }

        // Un combo: qué trae, y lo que no lleva.
        $partes = [];

        if ($esCombo) {
            $partes = self::partesDeCombo($celdas['combo']['texto']);

            if ($partes === []) {
                $marcar('combo', 'Escribí qué trae así: 1 CHAMPU 700 ML + 1 ACONDICIONADOR 300 ML.');
            } else {
                $vista['ver']['combo'] = implode(' + ', array_map(static fn (array $p): string => Cantidad::formatear($p['cantidad']).' '.Mayusculas::aplicar($p['nombre']).($p['sabor'] !== '' ? ' · '.Mayusculas::aplicar($p['sabor']) : ''), $partes));
            }

            foreach (['sabor' => 'sabor', 'presentacion' => 'presentación', 'trae' => 'presentación', 'codigo_presentacion' => 'presentación', 'precio_presentacion' => 'presentación', 'ganancia_presentacion' => 'presentación', 'existencia' => 'existencia propia'] as $clave => $que) {
                if ($celdas[$clave]['texto'] !== '') {
                    $marcar($clave, "Un combo no lleva {$que}: descuenta de lo que trae.");
                }
            }

            $empaque = $trae = $codigoEmpaque = $precioEmpaque = null;
            $existencia = null;
        } else {
            // La presentación: la caja, el fardo, el quintal.
            [$empaque, $trae, $codigoEmpaque, $precioEmpaque] = $this->revisarPresentacion($numero, $celdas, $contexto, $forma, $vendePor, $codigo, $marcar, $vista, [
                'costo' => $costoBase, 'ganancia' => $ganancia, 'ganancia_empaque' => $gananciaEmpaque, 'tasa' => $tasa,
            ]);
        }

        // Con pérdida o más caro que sueltas (14-dic-2026): avisa, no frena.
        if ($tasa !== null) {
            $avisos = [
                AvisosDePrecio::conPerdida($precio, $costoBase, $tasa),
                $empaque !== null && $trae !== null && $costoBase !== null
                    ? self::deLaPresentacion($empaque, AvisosDePrecio::conPerdida($precioEmpaque, Dinero::multiplicar($costoBase, $trae), $tasa))
                    : null,
                $empaque !== null && $trae !== null ? AvisosDePrecio::masCaraQueSueltas($precioEmpaque, $trae, $precio, $empaque) : null,
            ];
            $vista['avisos'] = array_values(array_filter($avisos, static fn (?string $aviso): bool => $aviso !== null));
        }

        $vista['mal'] = array_values(array_unique($vista['mal']));

        return ['vista' => $vista, 'datos' => [
            'nombre'         => $nombre,
            'sabor'          => $sabor,
            'categoria'      => is_array($categoria) ? $categoria['id'] : null,
            'vende_por'      => $vendePor,
            'forma'          => $forma,
            'tasa'           => $tasa,
            'ganancia'       => $ganancia,
            'costo'          => $costo,
            'costo_base'     => $costoBase,
            'precio'         => $precio,
            'codigo'         => $codigo,
            'empaque'        => $empaque,
            'trae'           => $trae,
            'codigo_empaque' => $codigoEmpaque,
            'precio_empaque' => $precioEmpaque,
            // Solo con presentación: sin ella no hay a quién ponérsela.
            'ganancia_empaque' => $empaque !== null ? $gananciaEmpaque : null,
            'existencia'       => $existencia !== null ? Cantidad::formatear($existencia) : null,
            'partes'           => $partes,
            'textos'           => array_map(static fn (array $c): string => self::normal($c['texto']), $celdas),
        ]];
    }

    /**
     * La presentación grande de la fila, si trae: su nombre como está en el
     * catálogo, cuántas trae, su código y su precio (escrito o calculado).
     *
     * @param array<string, array{texto: string, numero: bool}> $celdas
     * @param array{codigos_en_catalogo: array<string, string>, codigos_en_archivo: array<string, list<int>>} $contexto
     * @param ?array{empaques: array<string, int>, decimales: bool} $forma
     * @param callable(string, string): void $marcar
     * @param Vista $vista
     * @param array{costo: ?string, ganancia: ?string, ganancia_empaque: ?string, tasa: ?string} $cuenta
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string}
     */
    private function revisarPresentacion(int $numero, array $celdas, array $contexto, ?array $forma, ?string $vendePor, ?string $codigo, callable $marcar, array &$vista, array $cuenta): array
    {
        $nombre = $celdas['presentacion']['texto'];
        $traeEscrito = $celdas['trae']['texto'];

        if ($nombre === '') {
            if ($traeEscrito !== '' || $celdas['codigo_presentacion']['texto'] !== '' || $celdas['precio_presentacion']['texto'] !== '' || $celdas['ganancia_presentacion']['texto'] !== '') {
                $marcar('presentacion', 'Falta la presentación (Caja, Fardo…) de «Trae».');
            }

            return [null, null, null, null];
        }

        if ($forma === null) {
            return [null, null, null, null];
        }

        $empaque = null;

        foreach (array_keys($forma['empaques']) as $valor) {
            if (self::normal((string) $valor) === self::normal($nombre)) {
                $empaque = (string) $valor;
            }
        }

        if ($empaque === null) {
            $marcar('presentacion', "«{$nombre}» no es una presentación de {$vendePor}: ".implode(', ', array_keys($forma['empaques'])).'.');

            return [null, null, null, null];
        }

        $trae = Cantidad::leer($traeEscrito);

        if ($trae === null || Dinero::comparar($trae, '1', Cantidad::ESCALA) <= 0 || (! $forma['decimales'] && Cantidad::tieneDecimales($trae))) {
            $marcar('trae', "Decí cuántas trae {$empaque}: un número entero mayor que 1.");

            return [$empaque, null, null, null];
        }

        $vista['ver']['presentacion'] = $empaque.' de '.Cantidad::formatear($trae);

        // Su código: el mismo de la unidad vale (lo comparten).
        [$codigoEmpaque, $problema] = self::leerCodigo($celdas['codigo_presentacion']);

        if ($problema !== null) {
            $marcar('codigo_presentacion', $problema);
        } elseif ($codigoEmpaque !== null && $codigoEmpaque !== $codigo) {
            $vista['ver']['codigo_presentacion'] = $codigoEmpaque;
            $repetido = $this->codigoRepetido($codigoEmpaque, $numero, $contexto);

            if ($repetido !== null) {
                $marcar('codigo_presentacion', $repetido);
            }
        }

        // Su precio: el escrito, o el de su ganancia (la propia, o la del
        // producto si no trae una).
        $precio = NumeroEscrito::leer($celdas['precio_presentacion']['texto']);
        $ganancia = $cuenta['ganancia_empaque'] ?? $cuenta['ganancia'];

        if ($cuenta['ganancia_empaque'] !== null) {
            $vista['ver']['ganancia_presentacion'] = Cantidad::formatear($cuenta['ganancia_empaque']).' %';
        }

        if ($celdas['precio_presentacion']['texto'] !== '' && ($precio === null || Dinero::comparar($precio, '0') <= 0)) {
            $marcar('precio_presentacion', 'El precio de la presentación va en lempiras, mayor que cero.');
            $precio = null;
        } elseif ($precio === null && $cuenta['costo'] !== null && ! Dinero::esCero($cuenta['costo']) && $ganancia !== null && $cuenta['tasa'] !== null) {
            $precio = $this->alta->sugeridos($cuenta['costo'], $ganancia, $cuenta['tasa'], $trae)['empaque'];
            $vista['calculado'][] = 'precio_presentacion';
        } elseif ($precio === null) {
            $marcar('precio_presentacion', "Falta el precio de {$empaque} (o el costo y la ganancia para calcularlo).");
        }

        if ($precio !== null) {
            $vista['ver']['precio_presentacion'] = self::monto($precio);
        }

        return [$empaque, $trae, $codigoEmpaque !== $codigo ? $codigoEmpaque : null, $precio];
    }

    /** «Fardo: Se vende con pérdida…», o null. */
    private static function deLaPresentacion(string $empaque, ?string $aviso): ?string
    {
        return $aviso === null ? null : "{$empaque}: {$aviso}";
    }

    // ── Entre filas ──────────────────────────────────────────────────────

    /**
     * Las filas del mismo nombre: un nombre sin sabor va una sola vez; con
     * sabor, cada fila es un sabor y todas dicen lo mismo de categoría, forma
     * de vender, presentación, ISV y ganancia.
     *
     * @param array<int, Leida> $leidas
     *
     * @return array{0: array<string, list<int>>, 1: list<array{0: int, 1: string, 2: string}>} los nombres (`NombreDeProducto::clave`) → filas, y los errores (fila, columna, mensaje)
     */
    private function revisarGrupos(array $leidas): array
    {
        $grupos = [];
        $marcas = [];

        foreach ($leidas as $numero => $leida) {
            $nombre = NombreDeProducto::clave($leida['datos']['nombre']);

            if ($nombre !== '') {
                $grupos[$nombre][] = $numero;
            }
        }

        $encabezados = self::columnas();

        foreach ($grupos as $filas) {
            if (count($filas) < 2) {
                continue;
            }

            $conSabor = array_filter($filas, static fn (int $n): bool => $leidas[$n]['datos']['sabor'] !== '' && $leidas[$n]['datos']['partes'] === []);

            // El mismo nombre dos veces, sin sabores que los distingan.
            if (count($conSabor) !== count($filas)) {
                foreach ($filas as $n) {
                    $marcas[] = [$n, 'nombre', 'El nombre se repite en la fila '.self::otra($filas, $n).'.'];
                }

                continue;
            }

            $primera = $filas[0];
            $sabores = [];

            foreach ($filas as $n) {
                $sabor = mb_strtolower($leidas[$n]['datos']['sabor']);

                if (isset($sabores[$sabor])) {
                    $marcas[] = [$n, 'sabor', "El sabor se repite en la fila {$sabores[$sabor]}."];
                }

                $sabores[$sabor] ??= $n;

                if ($n === $primera) {
                    continue;
                }

                foreach (['categoria', 'se_vende_por', 'presentacion', 'trae', 'isv', 'ganancia', 'ganancia_presentacion'] as $clave) {
                    if ($leidas[$n]['datos']['textos'][$clave] !== $leidas[$primera]['datos']['textos'][$clave]) {
                        $marcas[] = [$n, $clave, "No dice lo mismo que la fila {$primera} en «{$encabezados[$clave]}»: los sabores van iguales."];
                    }
                }
            }
        }

        return [$grupos, $marcas];
    }

    /**
     * Lo que trae cada combo tiene que estar en el archivo o en el catálogo,
     * y si tiene sabores, decir cuál.
     *
     * @param array<int, Leida> $leidas
     * @param array<string, list<int>> $grupos
     *
     * @return list<array{0: int, 1: string, 2: string}> los errores: fila, columna, mensaje
     */
    private function revisarCombos(array $leidas, array $grupos): array
    {
        $marcas = [];

        foreach ($leidas as $numero => $leida) {
            foreach ($leida['datos']['partes'] as $parte) {
                $nombre = NombreDeProducto::clave($parte['nombre']);
                $sabor = mb_strtolower($parte['sabor']);
                $filas = $grupos[$nombre] ?? [];

                if ($filas !== []) {
                    if ($leidas[$filas[0]]['datos']['partes'] !== []) {
                        $marcas[] = [$numero, 'combo', "«{$parte['nombre']}» también es un combo: un combo no va adentro de otro."];

                        continue;
                    }

                    $sabores = array_map(static fn (int $n): string => mb_strtolower($leidas[$n]['datos']['sabor']), $filas);
                    $problema = self::problemaDeSabor($parte['nombre'], $sabor, array_values(array_filter($sabores)));
                } else {
                    $producto = NombreDeProducto::encontrar($parte['nombre']);
                    $problema = $producto instanceof Producto
                        ? self::problemaDeSabor($parte['nombre'], $sabor, array_keys($this->alta->basesPorSabor($producto)))
                        : "«{$parte['nombre']}» no está en el archivo ni en el catálogo.";
                }

                if ($problema !== null) {
                    $marcas[] = [$numero, 'combo', $problema];
                }
            }
        }

        return $marcas;
    }

    /**
     * @param list<string> $sabores los del producto, en minúsculas
     */
    private static function problemaDeSabor(string $nombre, string $sabor, array $sabores): ?string
    {
        return match (true) {
            $sabores === [] && $sabor !== ''                      => "«{$nombre}» no tiene sabores: quitá «· {$sabor}».",
            $sabores !== [] && $sabor === ''                      => "«{$nombre}» tiene sabores: escribí cuál, como «1 {$nombre} · ".Str::upper($sabores[0]).'».',
            $sabores !== [] && ! in_array($sabor, $sabores, true) => "«{$nombre}» no tiene el sabor «{$sabor}».",
            default                                               => null,
        };
    }

    /**
     * Los productos que se crearían: uno por nombre, con sus sabores; los
     * combos con lo que traen por nombre (se resuelve al importar).
     *
     * @param array<int, Leida> $leidas
     * @param array<string, list<int>> $grupos
     *
     * @return list<array{filas: list<int>, producto: ProductoNuevo, existencias: list<array{sabor: string, existencia: string, costo: string}>, partes: list<array{cantidad: string, nombre: string, sabor: string}>}>
     */
    private function armar(array $leidas, array $grupos): array
    {
        $salida = [];

        foreach ($grupos as $filas) {
            $primera = $leidas[$filas[0]]['datos'];
            $conSabores = $primera['sabor'] !== '';
            $sabores = [];
            $existencias = [];

            foreach ($filas as $n) {
                $datos = $leidas[$n]['datos'];

                if ($conSabores) {
                    $sabores[] = new SaborNuevo(
                        nombre: $datos['sabor'],
                        precio: (string) $datos['precio'],
                        costo: $datos['costo_base'],
                        codigo: $datos['codigo'],
                        codigoEmpaque: $datos['codigo_empaque'],
                        precioEmpaque: $datos['precio_empaque'],
                    );
                }

                if ($datos['existencia'] !== null) {
                    $existencias[] = ['sabor' => $datos['sabor'], 'existencia' => $datos['existencia'], 'costo' => (string) $datos['costo']];
                }
            }

            $salida[] = [
                'filas'    => $filas,
                'producto' => new ProductoNuevo(
                    nombre: $primera['nombre'],
                    categoriaId: (int) $primera['categoria'],
                    seVendePor: (string) $primera['vende_por'],
                    tasaIsv: (string) $primera['tasa'],
                    ganancia: $primera['ganancia'],
                    precio: (string) $primera['precio'],
                    costo: $primera['costo_base'],
                    codigo: $conSabores ? null : $primera['codigo'],
                    empaque: $primera['empaque'],
                    trae: $primera['trae'],
                    codigoEmpaque: $conSabores ? null : $primera['codigo_empaque'],
                    precioEmpaque: $conSabores ? null : $primera['precio_empaque'],
                    sabores: $sabores,
                    gananciaEmpaque: $primera['ganancia_empaque'],
                ),
                'existencias' => $existencias,
                'partes'      => $primera['partes'],
            ];
        }

        return $salida;
    }

    // ── Piezas de la revisión ────────────────────────────────────────────

    /**
     * @param Vista $vista
     *
     * @return Vista
     */
    private static function conMarca(array $vista, string $clave, string $mensaje): array
    {
        $vista['errores'][] = $mensaje;

        if (! in_array($clave, $vista['mal'], true)) {
            $vista['mal'][] = $clave;
        }

        return $vista;
    }

    /**
     * @param list<int> $filas
     */
    private static function otra(array $filas, int $numero): int
    {
        foreach ($filas as $fila) {
            if ($fila !== $numero) {
                return $fila;
            }
        }

        return $numero;
    }

    /**
     * «1 CHAMPU 700 ML + 2 x JABÓN + MALTEADA SULA · VAINILLA»: cantidad
     * (1 si no dice), nombre y, después de «·», el sabor. Vacío si no se
     * entiende.
     *
     * @return list<array{cantidad: string, nombre: string, sabor: string}>
     */
    private static function partesDeCombo(string $texto): array
    {
        $partes = [];

        foreach (preg_split('/\s*[+;]\s*/u', trim($texto)) ?: [] as $pedazo) {
            if (trim($pedazo) === '') {
                continue;
            }

            if (preg_match('/^\s*(?:(\d+(?:[.,]\d+)?)\s*(?:[x×*]\s*)?)?(.+?)\s*$/iu', $pedazo, $m) !== 1) {
                return [];
            }

            $cantidad = Cantidad::leer($m[1] !== '' ? $m[1] : '1');
            [$nombre, $sabor] = array_pad(array_map('trim', preg_split('/\s+·\s+|\s+-\s+/u', $m[2], 2) ?: [$m[2]]), 2, '');

            if ($cantidad === null || $nombre === '') {
                return [];
            }

            $partes[] = ['cantidad' => $cantidad, 'nombre' => $nombre, 'sabor' => $sabor];
        }

        return $partes;
    }

    /**
     * El código de la celda: normalizado, o el porqué está mal, o una nota.
     *
     * @param array{texto: string, numero: bool} $celda
     *
     * @return array{0: ?string, 1: ?string, 2: ?string} código, problema, nota
     */
    private static function leerCodigo(array $celda): array
    {
        $texto = (string) preg_replace('/\s+/', '', $celda['texto']);

        if ($texto === '') {
            return [null, null, null];
        }

        if (preg_match('/^\d+$/', $texto) === 1) {
            $largo = strlen($texto);

            // El EAN-8 sin su cero y el UPC-A sin el suyo: Excel los comió.
            if ($largo === 7 || $largo === 11) {
                return [null, "Tiene {$largo} dígitos. ¿Excel le quitó el 0 de adelante?", null];
            }

            if ($celda['numero'] && $largo > 15) {
                return [null, 'Excel lo guardó como número y lo cortó: ponele la columna como texto.', null];
            }

            if ($largo === 12) {
                return [CodigoBarras::normalizar($texto), null, 'Se guarda como '.CodigoBarras::normalizar($texto).'.'];
            }
        }

        return [CodigoBarras::normalizar($texto), null, null];
    }

    /**
     * @param array{codigos_en_catalogo: array<string, string>, codigos_en_archivo: array<string, list<int>>} $contexto
     */
    private function codigoRepetido(string $codigo, int $numero, array $contexto): ?string
    {
        if (isset($contexto['codigos_en_catalogo'][$codigo])) {
            return "Ya está en el catálogo como «{$contexto['codigos_en_catalogo'][$codigo]}». Quitala del Excel.";
        }

        $filas = $contexto['codigos_en_archivo'][$codigo] ?? [];

        return count($filas) > 1 ? 'El código se repite en la fila '.self::otra($filas, $numero).'.' : null;
    }

    /**
     * «Lácteos › Leche», «lacteos > leche» o solo «Leche» si no se repite.
     *
     * @param array{por_ruta: array<string, array{id: int, nombre: string}>, por_nombre: array<string, list<array{id: int, nombre: string}>>} $categorias
     *
     * @return array{id: int, nombre: string}|string la categoría, o el porqué no
     */
    private function categoriaDe(string $texto, array $categorias): array|string
    {
        if (trim($texto) === '') {
            return 'Falta la categoría.';
        }

        $partes = array_values(array_filter(array_map(self::normal(...), preg_split('/\s*[›>\/]\s*/u', $texto) ?: [])));

        if (count($partes) >= 2) {
            return $categorias['por_ruta'][implode(' > ', array_slice($partes, -2))] ?? 'No existe esa categoría.';
        }

        $candidatas = $categorias['por_nombre'][$partes[0] ?? ''] ?? [];

        return match (count($candidatas)) {
            0       => 'No existe esa categoría.',
            1       => $candidatas[0],
            default => 'Hay '.count($candidatas).' categorías «'.trim($texto).'»: escribila con su grupo, como en la lista.',
        };
    }

    /**
     * @return array{por_ruta: array<string, array{id: int, nombre: string}>, por_nombre: array<string, list<array{id: int, nombre: string}>>, por_ruta_texto: array<string, int>}
     */
    private static function categorias(): array
    {
        $porRuta = [];
        $porNombre = [];
        $porRutaTexto = [];

        foreach (Categoria::query()->with('parent:id,nombre')->where('activa', true)->get(['id', 'nombre', 'parent_id']) as $categoria) {
            $padre = $categoria->parent instanceof Categoria ? $categoria->parent->nombre : null;
            $etiqueta = $padre !== null ? $padre.' › '.$categoria->nombre : $categoria->nombre;
            $dato = ['id' => (int) $categoria->id, 'nombre' => $etiqueta];

            $porRuta[$padre !== null ? self::normal($padre).' > '.self::normal($categoria->nombre) : self::normal($categoria->nombre)] = $dato;
            $porNombre[self::normal($categoria->nombre)][] = $dato;
            $porRutaTexto[$etiqueta] = (int) $categoria->id;
        }

        uksort($porRutaTexto, static fn (string $a, string $b): int => strcmp(self::normal($a), self::normal($b)));

        return ['por_ruta' => $porRuta, 'por_nombre' => $porNombre, 'por_ruta_texto' => $porRutaTexto];
    }

    /**
     * «15», «15 %», «0.15» → 0.1500; «Exento», «0» → 0.0000; vacío → la
     * general. Null si no es ninguna de las tres.
     *
     * @return numeric-string|null
     */
    private static function tasaDe(string $texto): ?string
    {
        $t = self::normal(str_replace('%', '', $texto));
        $general = Dinero::redondear(is_numeric(config('honduras.impuestos.isv.tasa_general')) ? (string) config('honduras.impuestos.isv.tasa_general') : '0.15', 4);
        $licores = Dinero::redondear(is_numeric(config('honduras.impuestos.isv.tasa_alcohol_tabaco')) ? (string) config('honduras.impuestos.isv.tasa_alcohol_tabaco') : '0.18', 4);

        if ($t === '') {
            return $general;
        }

        if (in_array($t, ['exento', 'exenta', 'e', 'no'], true)) {
            return '0.0000';
        }

        $numero = NumeroEscrito::leer($t);

        if ($numero === null) {
            return null;
        }

        // «15» o «0.15»: los dos son el 15 %.
        $tasa = Dinero::comparar($numero, '1', 4) >= 0 ? Dinero::redondear(Dinero::dividir($numero, '100'), 4) : Dinero::redondear($numero, 4);

        foreach ([$general, $licores, '0.0000'] as $valida) {
            if (Dinero::comparar($tasa, $valida, 4) === 0) {
                return $valida;
            }
        }

        return null;
    }

    /**
     * @param callable(string, string): void $marcar
     *
     * @return numeric-string|null
     */
    private static function numero(string $texto, string $clave, string $mensaje, callable $marcar): ?string
    {
        if ($texto === '') {
            return null;
        }

        $numero = NumeroEscrito::leer($texto);

        if ($numero === null) {
            $marcar($clave, $mensaje);
        }

        return $numero;
    }

    /**
     * «1,060.00», «18.40», «726.1842»: como en el resto del sistema, sin la L.
     */
    private static function monto(string $valor): string
    {
        return Str::after(Dinero::formatearCosto($valor), 'L ');
    }

    /**
     * Para comparar lo que escribió la gente: sin tildes, en minúsculas y
     * con un solo espacio.
     */
    private static function normal(string $texto): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($texto))));
    }

    // ── Piezas de la plantilla ───────────────────────────────────────────

    /**
     * @param list<string> $valores
     */
    private function columnaDeLista(Worksheet $hoja, string $columna, string $titulo, array $valores): void
    {
        $hoja->setCellValue("{$columna}1", $titulo);
        $hoja->getStyle("{$columna}1")->getFont()->setBold(true);
        $hoja->getColumnDimension($columna)->setWidth($columna === 'A' ? 44 : 18);

        foreach ($valores as $i => $valor) {
            $hoja->setCellValueExplicit($columna.($i + 2), $valor, 's');
        }
    }

    private function lista(Worksheet $hoja, string $rango, string $formula, string $estilo, string $mensaje): void
    {
        $validacion = new DataValidation;
        $validacion->setType(DataValidation::TYPE_LIST)
            ->setErrorStyle($estilo)
            ->setAllowBlank(true)
            ->setShowDropDown(true)
            ->setShowErrorMessage(true)
            ->setErrorTitle('Revisá el valor')
            ->setError($mensaje)
            ->setFormula1($formula);

        $hoja->setDataValidation($rango, $validacion);
    }

    private function instrucciones(Worksheet $hoja): void
    {
        $filas = [
            ['Cómo llenar la plantilla', ''],
            ['', ''],
            ['Una fila por producto. La caja, el fardo o el quintal van en la MISMA fila, en «Presentación» y «Trae».', ''],
            ['Si una fila tiene un error, no se importa nada: el sistema te dice cuál y la corregís acá.', ''],
            ['', ''],
            ['Columna', 'Qué va'],
            ['Código', 'El código de barras de la unidad (o de la libra). Opcional: sin código se busca por nombre en caja.'],
            ['Nombre', 'Obligatorio. No puede repetirse con uno que ya está en el catálogo.'],
            ['Sabor', 'Opcional. Una fila por sabor con el MISMO nombre: cada sabor con su código, su costo, su precio y su existencia. Categoría, presentación, ISV y ganancia van iguales en todas.'],
            ['Categoría', 'Obligatoria. Elegila de la lista (hoja «Listas»). Si no existe, creala primero en Catálogo → Categorías.'],
            ['Se vende por', $this->alta->listaDeFormas().'. Vacío = '.(string) array_key_first($this->alta->formas()).'.'],
            ['Presentación', 'Opcional: Caja, Fardo, Six pack… (o Arroba, Quintal si se vende por libra).'],
            ['Trae', 'Cuántas unidades (o libras) trae la presentación. Ej: 24.'],
            ['Código de la presentación', 'El código de la caja o el fardo, si trae el suyo.'],
            ['ISV', '15, 18 o Exento. Vacío = 15.'],
            [CostoConIsv::etiqueta(), 'De UNA unidad (o libra), como viene en la factura. Obligatorio si trae existencia.'],
            ['Ganancia %', 'Ej: 15. Con costo y ganancia, el precio vacío se calcula y se cierra al lempira.'],
            ['Precio', 'De la unidad (o libra), con ISV incluido. Vacío = se calcula con la ganancia.'],
            ['Precio de la presentación', 'Vacío = se calcula con la ganancia.'],
            ['Existencia', 'Lo que hay hoy, en unidades (o libras). Entra al inventario como «CARGA INICIAL» al costo de la fila.'],
            ['Combo de', 'Solo para combos de productos distintos: qué trae, separado por «+». Ej: 1 CHAMPU 700 ML + 1 ACONDICIONADOR 300 ML. Con sabor: 1 MALTEADA SULA · VAINILLA. Un combo no lleva existencia: descuenta de lo que trae.'],
            ['', ''],
            ['Ejemplo', ''],
            ['Código', '7421000112233'],
            ['Nombre', 'GASEOSA COLA 600 ML'],
            ['Categoría', 'Bebidas y refrescos › Gaseosas'],
            ['Se vende por', 'Unidad'],
            ['Presentación / Trae', 'Fardo / 12'],
            ['ISV', '15'],
            [CostoConIsv::etiqueta(), '20.70'],
            ['Ganancia %', '20'],
            ['Precio', '(vacío → L 25.00)'],
            ['Existencia', '120'],
        ];

        foreach ($filas as $i => [$a, $b]) {
            $hoja->setCellValueExplicit('A'.($i + 1), $a, 's');
            $hoja->setCellValueExplicit('B'.($i + 1), $b, 's');
        }

        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $hoja->getStyle('A6:B6')->getFont()->setBold(true);
        $hoja->getStyle('A23')->getFont()->setBold(true);
        $hoja->getColumnDimension('A')->setWidth(28);
        $hoja->getColumnDimension('B')->setWidth(110);
    }
}
