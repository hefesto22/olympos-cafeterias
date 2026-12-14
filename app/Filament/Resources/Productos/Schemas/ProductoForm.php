<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Schemas;

use App\Domain\ValueObjects\CodigoBarras;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Existencia;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\CodigosDeBarraService;
use App\Services\Catalogo\GenerarVariantesService;
use App\Services\Catalogo\GuardarImagenesService;
use App\Services\Catalogo\PrecioSugeridoService;
use App\Services\Catalogo\SurtidoService;
use App\Support\AvisosDePrecio;
use App\Support\Cantidad;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use App\Support\ImageOptimizer;
use App\Support\Mayusculas;
use App\Support\Negocio;
use App\Support\NombreDeProducto;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Formulario de producto — el más complejo del panel (§10.7).
 *
 * El requisito duro: la dueña debe VER las variantes que se van a crear antes
 * de crearlas, con precio y SKU editables por fila, y poder descartar las
 * combinaciones que su tienda no maneja.
 *
 * 14-oct-2026: la matriz se arma sola al marcar o desmarcar (antes con un
 * botón "Generar matriz"). recalcularMatriz conserva por clave lo que ya se
 * escribió, así que marcar el fardo después de poner el precio de la unidad
 * no pierde nada.
 *
 * `valores` y `matriz` NO son columnas de `productos`: van con
 * dehydrated(false) y los persiste la Page llamando a GenerarVariantesService,
 * que es la única puerta que escribe variantes (§11).
 */
class ProductoForm
{
    /**
     * Una sola página, sin pestañas (14-oct-2026). "Que tenga mejor diseño,
     * distribución y que sea eficiente": con cuatro pestañas había que ir y
     * venir para cargar un producto, y la de Estado tenía un solo interruptor.
     *
     *   ┌ Producto (nombre, tipo, categoría…) ┐┌ Venta y vitrina ┐
     *   │                                     ││ Fotos           │
     *   └─────────────────────────────────────┘└─────────────────┘
     *   ┌ Presentaciones y precios (ancho completo: la matriz) ───┐
     *
     * La matriz se arma sola: al elegir el tipo aparece la primera
     * presentación ya marcada, y cada casilla que se marca o desmarca agrega o
     * quita su fila conservando lo escrito. Antes había que acordarse de
     * apretar "Generar matriz" hasta para un artículo sin presentaciones.
     */
    public static function configure(Schema $schema): Schema
    {
        if (Negocio::actual()->usa('inventario')) {
            return $schema->components(self::enCuatroPasos());
        }

        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make([self::seccionProducto()])
                        ->columnSpan(['lg' => 2]),
                    Group::make([self::seccionVenta(), self::seccionFotos()])
                        ->columnSpan(['lg' => 1]),
                ]),

            self::seccionSurtido(),

            self::seccionPresentaciones(),
        ]);
    }

    /**
     * CON INVENTARIO, EN CUATRO PASOS (6-dic-2026, diseño aprobado por
     * Mauricio): "¿acá cómo creamos ese producto y sus presentaciones?". La
     * tabla de sabor × presentación con nueve columnas no se entendía y el
     * tipo «Combo» lo mandaba por otro camino. Ahora se lee de arriba abajo:
     *
     *   1 · El producto (el tipo ya puesto, en una línea)
     *   2 · ¿Viene en sabores?  Un solo sabor | Varios sabores
     *   3 · ¿Cómo se vende y cómo llega?  una fila por presentación: lo que
     *       trae, el costo, la ganancia y el precio, una sola vez para todos
     *       los sabores
     *   4 · Códigos de barras  sabor × presentación, escaneando uno tras otro;
     *       abajo la caja surtida
     *
     * y a la derecha «Así queda»: qué pasa al vender, al comprar y en
     * existencias. Por debajo sigue siendo la misma `matriz` de siempre (una
     * fila por variante): cada campo de los pasos 3 y 4 apunta a su fila, así
     * que lo que guarda GuardarMatrizVariantesService no cambia.
     *
     * @return list<Component>
     */
    private static function enCuatroPasos(): array
    {
        if (self::formularioSimple()) {
            return self::enUnaPantalla();
        }

        return [
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make([
                        self::seccionProducto(),
                        self::seccionSabores(),
                        self::seccionSurtido(),
                        self::seccionComoSeVende(),
                        self::seccionCodigos(),
                    ])->columnSpan(['lg' => 2]),
                    Group::make([
                        self::seccionAsiQueda(),
                        self::seccionVenta(),
                        self::seccionFotos(),
                    ])->columnSpan(['lg' => 1]),
                ]),
        ];
    }

    /**
     * EL FORMULARIO DEL SÚPER (14-dic-2026, diseño aprobado por Mauricio):
     * "registrar productos debería de ser fácil y rápido… ese de se vende por
     * no tiene lógica si después se puede volver a seleccionar… debería de
     * haber para marcar cómo se compra". En una sola pantalla:
     *
     *   El producto       nombre, categoría, EL costo de la unidad (uno solo:
     *                     el de cada presentación sale de lo que trae) y el ISV
     *   Presentaciones    una fila por presentación: ¿se vende?, ¿se compra?,
     *                     cuánto trae, su código, su costo, SU ganancia y su
     *                     precio final (con ganancia e ISV, cerrado al lempira)
     *   Viene en sabores  un interruptor, no un paso
     *   Más datos         descripción y fotos, cerrado: son de la vitrina
     *
     * Sin «Se vende por» ni la línea del tipo: la libra se elige con un
     * enlace debajo de la tabla y el combo tiene su botón en la lista. Por
     * debajo sigue siendo la misma `matriz` (más `se_vende` y `se_compra` en
     * cada fila): lo que guarda GuardarMatrizVariantesService no cambia.
     */
    private static function formularioSimple(): bool
    {
        return Negocio::actual()->usa('inventario') && Negocio::actual()->tipoPorDefecto() !== null;
    }

    /**
     * @return list<Component>
     */
    private static function enUnaPantalla(): array
    {
        // La tabla va a lo ancho (14-dic-2026, "eso de que tenga que hacer
        // scroll lateral no me gusta"): en la columna de 2/3 no cabía.
        return [
            // "Aprovechá mejor el espacio": «Más datos» llena el hueco bajo
            // el producto, y «Así queda» va a lo ancho, en columnas.
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make([self::seccionProducto(), self::seccionSurtido(), self::seccionMasDatos()])->columnSpan(['lg' => 2]),
                    Group::make([self::seccionVenta()])->columnSpan(['lg' => 1]),
                ]),
            self::seccionPresentacionesSimple()->columnSpanFull(),
            self::seccionCodigos()
                ->heading('Códigos de barras de cada sabor u olor')
                ->visible(fn (Get $get): bool => self::conSabores((array) ($get('matriz') ?? [])))
                ->columnSpanFull(),
            self::seccionAsiQueda()->columnSpanFull(),
        ];
    }

    private static function seccionPresentacionesSimple(): Section
    {
        return Section::make(fn (Get $get): string => (bool) $get('es_surtido') ? 'Código y precio' : 'Presentaciones, códigos y precios')
            ->description(fn (Get $get): string => (bool) $get('es_surtido')
                ? 'El precio del combo ya lleva el ISV.'
                : 'Marcá cómo se vende y cómo te llega. El costo se escribe en una sola, como viene en la factura (la unidad o el fardo): las demás salen solas. El precio ya lleva la ganancia y el ISV.')
            ->icon('heroicon-o-table-cells')
            ->key('presentaciones')
            // El salto del lector recorre las casillas de código de la tabla.
            ->extraAttributes(['data-codigos' => 'si'])
            ->visible(fn (Get $get): bool => filled($get('tipo_producto_id')))
            ->schema([
                Hidden::make('mas_presentaciones')->default(false)->dehydrated(false),
                Hidden::make('con_sabores')->default('uno')->dehydrated(false),

                /*
                 * Lo que mueve la matriz por dentro: las casillas de siempre
                 * (`valores`) y la ganancia del producto, escondidas. Las
                 * marcas de la tabla las llenan; un test o una llamada que
                 * las cambie directo sigue armando la matriz igual.
                 */
                Group::make(fn (Get $get): array => [
                    ...self::casillasOcultas($get('tipo_producto_id')),
                    TextInput::make('ganancia')
                        ->hiddenLabel()
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(1000)
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            self::recalcularTodo($get, $set);
                        }),
                ])->extraAttributes(['class' => 'hidden']),

                Group::make(fn (Get $get): array => self::tablaDePresentaciones($get)),

                Text::make(fn (Get $get, string $operation): HtmlString => self::enlacesDePresentaciones($get, $operation))
                    ->visible(fn (Get $get): bool => ! (bool) $get('es_surtido')),

                Text::make('El costo es el promedio del inventario: cambia con cada entrada.')
                    ->visible(fn (Get $get): bool => self::costoDeLaUnidadFijo($get) && ! (bool) $get('es_surtido')),

                Toggle::make('mismo_precio')
                    ->label(fn (Get $get): string => 'Mismo precio para los '.count(self::ordenDeSabores((array) ($get('matriz') ?? []))).' sabores u olores')
                    ->helperText('Apagalo si un sabor cuesta distinto: abajo, en los códigos de cada sabor, aparece su precio.')
                    ->onColor('success')
                    ->default(true)
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        self::recalcularTodo($get, $set, precios: false);
                    })
                    ->visible(fn (Get $get): bool => count(self::ordenDeSabores((array) ($get('matriz') ?? []))) >= 2),

                Group::make(fn (Get $get): array => self::camposDeSaboresSimple($get))
                    ->visible(fn (Get $get): bool => self::muestraSabores($get)),

                self::interruptorDeOtrosCodigos()
                    ->visible(fn (Get $get): bool => ! self::conSabores((array) ($get('matriz') ?? [])) && self::presentacionesDelTipo($get('tipo_producto_id')) !== []),
            ]);
    }

    /**
     * Las presentaciones del tipo, en su orden: UNIDAD, BOLSA, PAQUETE…
     *
     * @return list<array{id: int, nombre: string, atributo: int}>
     */
    private static function presentacionesDelTipo(mixed $tipoProductoId): array
    {
        if (! is_numeric($tipoProductoId)) {
            return [];
        }

        $atributo = Atributo::query()
            ->with('valores')
            ->where('tipo_producto_id', (int) $tipoProductoId)
            ->where('genera_variante', true)
            ->where('valores_libres', false)
            ->orderBy('orden')
            ->first();

        if (! $atributo instanceof Atributo) {
            return [];
        }

        $lista = $atributo->valores
            ->sortBy('orden')
            ->map(static fn (AtributoValor $valor): array => ['id' => (int) $valor->id, 'nombre' => (string) $valor->valor, 'atributo' => (int) $atributo->id])
            ->values()
            ->all();

        return array_values($lista);
    }

    /** Las que se ven sin abrir «Más presentaciones». */
    private const PRESENTACIONES_A_LA_VISTA = ['unidad', 'fardo', 'caja', 'six pack', 'paquete', 'libra', 'arroba', 'quintal'];

    /**
     * La tabla: una fila por presentación. Las marcadas apuntan a su fila de
     * la matriz (con sabores, a la del primero: lo que se escribe ahí lo toman
     * los demás); las no marcadas van en gris.
     *
     * @return list<Component>
     */
    private static function tablaDePresentaciones(Get $get): array
    {
        $presentaciones = self::presentacionesDelTipo($get('tipo_producto_id'));

        // El combo no tiene presentaciones: una sola fila y su código.
        if ($presentaciones === []) {
            return [...self::tablaDePrecios($get), self::campoCodigoDelProducto()->prefixIcon('heroicon-o-qr-code')];
        }

        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);
        $conSabores = self::conSabores($matriz);
        $principal = $conSabores ? null : self::indicePrincipal($matriz);
        $ids = array_column($presentaciones, 'id');
        $claves = [];

        foreach (self::filasDePrecios($matriz) as $clave) {
            $presentacion = is_array($matriz[$clave] ?? null) ? self::presentacionDeFila($matriz[$clave], $ids) : null;

            if ($presentacion !== null) {
                $claves[$presentacion] ??= $clave;
            }
        }

        $mas = (bool) $get('mas_presentaciones');
        $filas = [];

        foreach ($presentaciones as $presentacion) {
            $clave = $claves[$presentacion['id']] ?? null;

            if ($clave === null && ! $mas && ! in_array(mb_strtolower($presentacion['nombre']), self::PRESENTACIONES_A_LA_VISTA, true)) {
                continue;
            }

            $filas[] = self::filaDePresentacion($presentacion, $clave, $principal, $conSabores);
        }

        $encabezado = [
            self::encabezado('Presentación')->columnSpan(2),
            self::encabezado('¿Se vende?')->columnSpan(1),
            self::encabezado('¿Se compra?')->columnSpan(1),
            self::encabezado('Trae', derecha: true)->columnSpan(1),
            self::encabezado('Código de barras')->columnSpan(3),
            self::textoDeCelda(fn (Get $get): HtmlString => new HtmlString(
                '<span class="block text-end text-xs font-semibold text-gray-500 dark:text-gray-400">'.e(self::etiquetaDeCosto($get)).'</span>'
            ))->columnSpan(1),
            self::encabezado('Ganancia %', derecha: true)->columnSpan(1),
            self::encabezado('Precio', derecha: true)->columnSpan(2),
        ];

        // A lo ancho cabe sin correrse; en el celular sí se corre.
        return [self::tabla($encabezado, $filas, 12, '46rem')];
    }

    /**
     * Una fila de la tabla. Sin marcar, solo el nombre y las dos casillas.
     *
     * @param array{id: int, nombre: string, atributo: int} $presentacion
     *
     * @return list<Component>
     */
    private static function filaDePresentacion(array $presentacion, int|string|null $clave, int|string|null $principal, bool $conSabores): array
    {
        $id = $presentacion['id'];
        $guion = static fn (int $columnas): Text => self::textoDeCelda(self::celdaDeTexto('<span class="text-gray-400 dark:text-gray-500">—</span>'))->columnSpan($columnas);
        $guionDerecha = static fn (int $columnas): Text => self::textoDeCelda(self::celdaDeTexto('<span class="text-gray-400 dark:text-gray-500">—</span>', derecha: true))->columnSpan($columnas);
        $marca = static fn (string $cual, string $etiqueta): Checkbox => Checkbox::make("marcas.{$id}.{$cual}")
            ->label($etiqueta.' '.$presentacion['nombre'])
            ->hiddenLabel()
            ->dehydrated(false)
            ->live()
            ->afterStateUpdated(function (Get $get, Set $set): void {
                self::aplicarMarcas($get, $set);
            })
            ->extraAttributes(['class' => 'mt-2.5'])
            ->columnSpan(1);

        $nombre = self::textoDeCelda(self::celdaDeTexto(
            '<span class="font-semibold '.($clave === null ? 'text-gray-500 dark:text-gray-400' : 'text-gray-950 dark:text-white').'">'.e($presentacion['nombre']).'</span>'
        ))->columnSpan(2);

        if ($clave === null) {
            return [$nombre, $marca('vende', 'Se vende'), $marca('compra', 'Se compra'), $guionDerecha(1), $guion(3), $guionDerecha(1), $guionDerecha(1), $guionDerecha(2)];
        }

        $fila = "matriz.{$clave}";
        $seVende = static fn (Get $get): bool => (bool) ($get("{$fila}.se_vende") ?? true);

        $trae = Group::make([
            TextInput::make("{$fila}.factor_base")
                ->label('Cuántas trae')
                ->hiddenLabel()
                ->numeric()
                ->minValue(0.001)
                ->placeholder('¿?')
                ->required(fn (Get $get): bool => filled($get("{$fila}.base")))
                ->validationMessages(['required' => '¿Cuántas trae?'])
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->dehydrated(false)
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set) use ($clave): void {
                    // El costo del fardo escrito antes de decir cuántas trae.
                    $campo = Negocio::actual()->costoConIsv() ? 'costo_isv' : 'costo';
                    $unidad = self::claveDeLaUnidad((array) ($get('matriz') ?? []));
                    $deLaUnidad = $unidad !== null ? $get("matriz.{$unidad}.{$campo}") : null;

                    if (! is_numeric($deLaUnidad) || Dinero::esCero($deLaUnidad)) {
                        self::costoDesdeFila($get, $set, $clave, $get("matriz.{$clave}.{$campo}"));

                        return;
                    }

                    self::recalcularTodo($get, $set);
                })
                ->visible(fn (Get $get): bool => filled($get("{$fila}.base"))),
            self::textoDeCelda(self::celdaDeTexto('1', derecha: true))
                ->visible(fn (Get $get): bool => blank($get("{$fila}.base"))),
        ])->columnSpan(1);

        $codigo = match (true) {
            $conSabores                             => self::textoDeCelda(self::celdaDeTexto('<span class="text-gray-500 dark:text-gray-400">por sabor, abajo</span>'))->columnSpan(3),
            (string) $clave === (string) $principal => Group::make([
                self::campoCodigoDelProducto()->hiddenLabel(),
                self::campoOtrosCodigos($clave),
            ])->dense()->columnSpan(3),
            default => self::celdaDeCodigo($clave, conPrecio: false)->columnSpan(3),
        };

        /*
         * 14-dic-2026: "costo de la unidad, no tiene sentido ahí". El costo
         * se escribe en la fila, en la que sea: la unidad o el fardo como
         * viene en la factura. Las demás salen de esa por lo que traen. Con
         * mercadería manda el promedio del inventario y no se escribe.
         */
        $costo = Group::make([
            TextInput::make("{$fila}.".(Negocio::actual()->costoConIsv() ? 'costo_isv' : 'costo'))
                ->label('Costo de '.$presentacion['nombre'])
                ->hiddenLabel()
                ->numeric()
                ->minValue(0)
                ->step('0.0001')
                ->placeholder('0.00')
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->dehydrated(false)
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($clave): void {
                    self::costoDesdeFila($get, $set, $clave, $state);
                })
                ->visible(fn (Get $get): bool => ! self::costoDeLaUnidadFijo($get) && ! (bool) $get('es_surtido')),
            self::textoDeCelda(fn (Get $get): HtmlString => self::costoDeFila((array) ($get('matriz') ?? []), (string) $clave, (bool) $get('es_surtido')))
                ->visible(fn (Get $get): bool => self::costoDeLaUnidadFijo($get) || (bool) $get('es_surtido')),
        ])->columnSpan(1);

        $ganancia = Group::make([
            TextInput::make("{$fila}.ganancia")
                ->label('Ganancia de '.$presentacion['nombre'])
                ->hiddenLabel()
                ->numeric()
                ->minValue(0)
                ->maxValue(1000)
                ->placeholder(fn (Get $get): string => is_numeric($get('ganancia')) ? self::porcentaje((string) $get('ganancia')) : '%')
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->dehydrated(false)
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($clave): void {
                    // La de la unidad es la del producto: las demás la toman
                    // si no tienen la suya.
                    if ((string) self::claveDeLaUnidad((array) ($get('matriz') ?? [])) === (string) $clave) {
                        $set('ganancia', is_numeric($state) ? (string) $state : null);
                    }

                    self::recalcularTodo($get, $set);
                })
                ->visible($seVende),
            self::textoDeCelda(self::celdaDeTexto('<span class="text-gray-400 dark:text-gray-500">—</span>', derecha: true))
                ->visible(fn (Get $get): bool => ! $seVende($get)),
        ])->columnSpan(1);

        $precio = Group::make([
            self::campoPrecio($clave),
            self::textoDeCelda(self::celdaDeTexto('<span class="text-gray-500 dark:text-gray-400">por sabor, abajo</span>', derecha: true))
                ->visible(fn (Get $get): bool => $seVende($get) && ! self::precioEnElPaso3($get)),
            self::textoDeCelda(self::celdaDeTexto('<span class="rounded-md bg-gray-100 px-1.5 py-0.5 text-xs font-medium text-gray-600 dark:bg-white/10 dark:text-gray-300" title="No sale en caja ni lleva precio: se recibe en Entradas como lo que trae.">Solo se compra</span>', derecha: true))
                ->visible(fn (Get $get): bool => ! $seVende($get)),
        ])->columnSpan(2);

        return [$nombre, $marca('vende', 'Se vende'), $marca('compra', 'Se compra'), $trae, $codigo, $costo, $ganancia, $precio];
    }

    /**
     * Las casillas de siempre (`valores`), escondidas: las llenan las marcas.
     * Si alguien las cambia directo, las marcas las siguen.
     *
     * @return list<CheckboxList>
     */
    private static function casillasOcultas(mixed $tipoProductoId): array
    {
        $presentaciones = self::presentacionesDelTipo($tipoProductoId);

        if ($presentaciones === []) {
            return [];
        }

        return [
            CheckboxList::make('valores.'.$presentaciones[0]['atributo'])
                ->hiddenLabel()
                ->options(array_column($presentaciones, 'nombre', 'id'))
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($presentaciones): void {
                    $marcadas = array_map(intval(...), (array) $state);
                    $marcas = (array) ($get('marcas') ?? []);

                    foreach ($presentaciones as $presentacion) {
                        $esta = in_array($presentacion['id'], $marcadas, true);
                        $antes = (array) ($marcas[$presentacion['id']] ?? []);
                        $estaba = (bool) ($antes['vende'] ?? false) || (bool) ($antes['compra'] ?? false);

                        if ($esta !== $estaba) {
                            $marcas[$presentacion['id']] = ['vende' => $esta, 'compra' => $esta];
                        }
                    }

                    $set('marcas', $marcas);
                    self::recalcularMatriz($get, $set);
                    self::marcarFilas($get, $set);
                })
                ->dehydrated(false),
        ];
    }

    /**
     * Una marca cambió: la presentación existe si se vende o se compra. Arma
     * la matriz, le pone las marcas a cada fila, el costo de la unidad y los
     * precios.
     */
    private static function aplicarMarcas(Get $get, Set $set): void
    {
        $presentaciones = self::presentacionesDelTipo($get('tipo_producto_id'));

        if ($presentaciones === []) {
            return;
        }

        $marcas = (array) ($get('marcas') ?? []);
        $ids = [];

        foreach ($presentaciones as $presentacion) {
            $marca = (array) ($marcas[$presentacion['id']] ?? []);

            if ((bool) ($marca['vende'] ?? false) || (bool) ($marca['compra'] ?? false)) {
                $ids[] = $presentacion['id'];
            }
        }

        $set('valores.'.$presentaciones[0]['atributo'], $ids);
        self::recalcularMatriz($get, $set);
        self::marcarFilas($get, $set);
        self::recalcularTodo($get, $set);
    }

    /**
     * `se_vende` y `se_compra` de cada fila, según la marca de su
     * presentación (en todos los sabores).
     */
    private static function marcarFilas(Get $get, Set $set): void
    {
        $ids = array_column(self::presentacionesDelTipo($get('tipo_producto_id')), 'id');

        if ($ids === []) {
            return;
        }

        $marcas = (array) ($get('marcas') ?? []);
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);

        foreach ($matriz as $indice => $fila) {
            $presentacion = is_array($fila) ? self::presentacionDeFila($fila, $ids) : null;

            if ($presentacion === null) {
                continue;
            }

            $marca = (array) ($marcas[$presentacion] ?? []);
            $matriz[$indice]['se_vende'] = (bool) ($marca['vende'] ?? true);
            $matriz[$indice]['se_compra'] = (bool) ($marca['compra'] ?? true);
        }

        $set('matriz', $matriz);
    }

    /**
     * @param array<mixed> $fila
     * @param list<int> $ids las presentaciones del tipo
     */
    private static function presentacionDeFila(array $fila, array $ids): ?int
    {
        foreach ((array) ($fila['valores'] ?? []) as $valor) {
            if (is_numeric($valor) && in_array((int) $valor, $ids, true)) {
                return (int) $valor;
            }
        }

        return null;
    }

    /**
     * Las marcas de un producto nuevo: la primera presentación (la unidad)
     * se vende; «se compra» nace apagado en todas (14-dic-2026, "en se
     * compra por defecto que venga desactivado todo"). Sin ninguna marcada,
     * Entradas recibe la unidad.
     *
     * @return array<int, array{vende: bool, compra: bool}>
     */
    private static function marcasIniciales(mixed $tipoProductoId): array
    {
        $marcadas = array_map(intval(...), array_merge(...array_values(array_map(static fn (mixed $ids): array => (array) $ids, self::valoresIniciales($tipoProductoId)))));
        $marcas = [];

        foreach (self::presentacionesDelTipo($tipoProductoId) as $presentacion) {
            $marcas[$presentacion['id']] = ['vende' => in_array($presentacion['id'], $marcadas, true), 'compra' => false];
        }

        return $marcas;
    }

    /**
     * Las marcas de un producto guardado, desde sus filas.
     *
     * @param array<int|string, mixed> $matriz
     *
     * @return array<int, array{vende: bool, compra: bool}>
     */
    private static function marcasDesde(array $matriz, mixed $tipoProductoId): array
    {
        $presentaciones = self::presentacionesDelTipo($tipoProductoId);
        $ids = array_column($presentaciones, 'id');
        $marcas = [];

        foreach ($presentaciones as $presentacion) {
            $marcas[$presentacion['id']] = ['vende' => false, 'compra' => false];
        }

        foreach ($matriz as $fila) {
            $presentacion = is_array($fila) ? self::presentacionDeFila($fila, $ids) : null;

            if ($presentacion !== null) {
                $antes = $marcas[$presentacion] ?? ['vende' => false, 'compra' => false];
                $marcas[$presentacion] = [
                    'vende'  => $antes['vende'] || (bool) ($fila['se_vende'] ?? true),
                    'compra' => $antes['compra'] || (bool) ($fila['se_compra'] ?? true),
                ];
            }
        }

        return $marcas;
    }

    /**
     * Un costo escrito en una fila (14-dic-2026). En la unidad, es el suyo;
     * en un empaque, la unidad cuesta eso entre lo que trae (el fardo de 24
     * a L 331.20 deja la unidad a L 13.80). Después todo sale de la unidad.
     */
    private static function costoDesdeFila(Get $get, Set $set, int|string $clave, mixed $costo): void
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);
        $unidad = self::claveDeLaUnidad($matriz);
        $factor = $matriz[$clave]['factor_base'] ?? null;

        if ($unidad !== null && (string) $unidad !== (string) $clave && is_numeric($costo) && is_numeric($factor) && Dinero::comparar((string) $factor, '0', Cantidad::ESCALA) > 0) {
            $set("matriz.{$unidad}.".(Negocio::actual()->costoConIsv() ? 'costo_isv' : 'costo'), self::costoLegible(Dinero::dividir((string) $costo, (string) $factor)));
        }

        self::recalcularTodo($get, $set);
    }

    private static function etiquetaDeCosto(Get $get): string
    {
        $tasa = is_numeric($get('tasa_isv_general')) ? (string) $get('tasa_isv_general') : self::tasaGeneral();

        return Negocio::actual()->costoConIsv() && Dinero::comparar($tasa, '0') > 0 ? 'Costo con ISV' : 'Costo';
    }

    /**
     * La fila de la que salen los demás costos: sin sabores, la principal;
     * con sabores, la unidad del primero.
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function claveDeLaUnidad(array $matriz): int|string|null
    {
        foreach (self::filasDePrecios($matriz) as $clave) {
            $fila = $matriz[$clave] ?? null;

            if (is_array($fila) && blank($fila['base'] ?? null)) {
                return $clave;
            }
        }

        return null;
    }

    private static function costoDeLaUnidadFijo(Get $get): bool
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);
        $unidad = self::claveDeLaUnidad($matriz);

        return $unidad !== null && (bool) ($matriz[$unidad]['costo_fijo'] ?? false);
    }

    /**
     * Debajo de la tabla: «+ Más presentaciones», la libra (solo al crear) y
     * lo que no se marca no se crea.
     */
    private static function enlacesDePresentaciones(Get $get, string $operation): HtmlString
    {
        $presentaciones = self::presentacionesDelTipo($get('tipo_producto_id'));
        $escondidas = array_values(array_filter($presentaciones, static fn (array $p): bool => ! in_array(mb_strtolower($p['nombre']), self::PRESENTACIONES_A_LA_VISTA, true)));
        $boton = static fn (string $texto, string $accion): string => '<button type="button" class="text-sm font-semibold text-primary-600 hover:underline dark:text-primary-400" x-on:click="'.e($accion).'">'.e($texto).'</button>';
        $enlaces = [];

        if ($escondidas !== []) {
            $enlaces[] = (bool) $get('mas_presentaciones')
                ? $boton('Menos presentaciones', "\$wire.set('data.mas_presentaciones', false)")
                : $boton('+ Más presentaciones ('.mb_strtolower(implode(', ', array_column($escondidas, 'nombre'))).')', "\$wire.set('data.mas_presentaciones', true)");
        }

        // Por libra o por unidad: es otro tipo, solo se cambia al crear.
        if ($operation === 'create') {
            $actual = is_numeric($get('tipo_producto_id')) ? TipoProducto::query()->whereKey((int) $get('tipo_producto_id'))->value('slug') : null;

            foreach (Negocio::actual()->altaRapida() as $forma => $slug) {
                if ($slug !== $actual && TipoProducto::query()->where('slug', $slug)->where('activo', true)->exists()) {
                    $enlaces[] = $boton('Se vende por '.mb_strtolower($forma), "\$wire.cambiarTipo('{$slug}')");
                }
            }
        }

        return new HtmlString(
            '<div class="flex flex-wrap items-center justify-between gap-x-5 gap-y-2">'
            .'<div class="flex flex-wrap gap-x-5 gap-y-2">'.implode('', $enlaces).'</div>'
            .'<span class="text-sm text-gray-500 dark:text-gray-400">Lo que no se marca no se crea.</span></div>'
        );
    }

    /**
     * «Viene en sabores»: un interruptor en vez del paso. Prendido, se
     * escriben los sabores; apagado, se quitan (si todavía no se guardaron).
     *
     * @return list<Component>
     */
    private static function camposDeSaboresSimple(Get $get): array
    {
        $campos = self::camposDeSabores($get);
        array_shift($campos);

        return [
            Toggle::make('sabores_on')
                // "Que diga sabores u olores, para que se entienda" (14-dic-2026).
                ->label('Viene en sabores u olores')
                ->helperText('La malteada de vainilla, fresa y chocolate; el Suavitel de lavanda y primavera: un solo producto, cada sabor u olor con su código y su existencia.')
                ->dehydrated(false)
                ->live()
                ->disabled(fn (?Producto $record, mixed $state): bool => (bool) $state && self::guardadoConSabores($record))
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                    $set('con_sabores', (bool) $state ? 'varios' : 'uno');

                    if ((bool) $state) {
                        return;
                    }

                    foreach (array_keys((array) ($get('libres') ?? [])) as $id) {
                        $set("libres.{$id}", []);
                    }

                    $set('surtida_activa', false);
                    self::recalcularMatriz($get, $set);
                    self::marcarFilas($get, $set);
                    self::recalcularTodo($get, $set);
                }),
            ...$campos,
        ];
    }

    /**
     * Descripción y fotos: son de la vitrina, van cerradas al final.
     */
    private static function seccionMasDatos(): Section
    {
        return Section::make('Más datos')
            ->description('Descripción y fotos, para la vitrina')
            ->icon('heroicon-o-photo')
            ->collapsible()
            ->collapsed()
            ->schema([self::campoDescripcion(), ...self::camposDeFotos()]);
    }

    /**
     * El número de cada paso: sin sabores (granel, por medida) el 2 no sale y
     * los de abajo suben uno.
     */
    private static function paso(Get $get, int $paso): string
    {
        return (string) ($paso >= 3 && ! self::muestraSabores($get) ? $paso - 1 : $paso);
    }

    /**
     * ¿El tipo tiene sabores? `libres` lo pone el tipo al elegirlo, con la
     * llave de su atributo de sabores (saboresIniciales): sin llave, no tiene.
     */
    private static function muestraSabores(Get $get): bool
    {
        $libres = $get('libres');

        return ! (bool) $get('es_surtido') && is_array($libres) && $libres !== [];
    }

    /**
     * PASO 2: "¿Viene en sabores?". Un solo sabor es lo normal y no pide nada
     * más; con «Varios sabores» se escriben, y cada uno lleva su código y su
     * existencia.
     */
    private static function seccionSabores(): Section
    {
        return Section::make('2 · ¿Viene en sabores o variedades?')
            ->icon('heroicon-o-swatch')
            ->visible(fn (Get $get): bool => self::muestraSabores($get))
            ->schema(fn (Get $get): array => self::camposDeSabores($get));
    }

    /**
     * @return list<Component>
     */
    private static function camposDeSabores(Get $get): array
    {
        $ids = array_keys((array) ($get('libres') ?? []));

        $campos = [
            ToggleButtons::make('con_sabores')
                ->hiddenLabel()
                ->options(['uno' => 'Un solo sabor', 'varios' => 'Varios sabores'])
                ->default('uno')
                ->grouped()
                ->dehydrated(false)
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                    if ($state === 'varios') {
                        return;
                    }

                    foreach (array_keys((array) ($get('libres') ?? [])) as $id) {
                        $set("libres.{$id}", []);
                    }

                    $set('surtida_activa', false);
                    self::recalcularMatriz($get, $set);
                    self::marcarFilas($get, $set);
                })
                // Guardado con sabores, cada uno tiene su existencia: no se
                // juntan de un clic. Se quita el sabor que ya no se vende.
                ->disableOptionWhen(fn (mixed $value, ?Producto $record): bool => $value === 'uno' && self::guardadoConSabores($record)),
        ];

        if ($ids === []) {
            return $campos;
        }

        $atributos = Atributo::query()->with('valores')->whereIn('id', $ids)->where('valores_libres', true)->get();

        foreach ($atributos as $atributo) {
            $campos[] = TagsInput::make("libres.{$atributo->id}")
                ->label('Sabores u olores')
                ->placeholder('Escribí el sabor u olor y Enter: VAINILLA, LAVANDA…')
                ->suggestions($atributo->valores->pluck('valor')->all())
                ->splitKeys(['Tab', ','])
                ->reorderable()
                ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
                ->helperText('Cada sabor u olor tiene su propio código y su propia existencia. No se crean productos aparte.')
                ->dehydrated(false)
                ->live()
                ->visible(fn (Get $get): bool => $get('con_sabores') === 'varios' || filled($get("libres.{$atributo->id}")))
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($atributo): void {
                    // Con la tienda en mayúsculas, la etiqueta también: «VAINILLA».
                    if (Mayusculas::activas() && is_array($state)) {
                        $set("libres.{$atributo->id}", array_values(array_map(
                            static fn (mixed $sabor): string => mb_strtoupper((string) $sabor, 'UTF-8'),
                            $state,
                        )));
                    }

                    if (is_array($state) && $state !== []) {
                        $set('con_sabores', 'varios');
                        $set('sabores_on', true);
                    }

                    self::recalcularMatriz($get, $set);
                    self::marcarFilas($get, $set);
                    self::repartirCajaSurtida($get, $set);
                });
        }

        return $campos;
    }

    private static function guardadoConSabores(?Producto $producto): bool
    {
        return $producto instanceof Producto && $producto->exists && $producto->variantes()
            ->where('activo', true)
            ->whereHas('valores.atributo', fn ($q) => $q->where('valores_libres', true))
            ->exists();
    }

    /**
     * PASO 3: una fila por presentación —la unidad, la caja— con lo que trae,
     * el costo, la ganancia y el precio. Con sabores son las filas del
     * primero, y lo que se escribe ahí lo toman los demás.
     */
    private static function seccionComoSeVende(): Section
    {
        return Section::make(fn (Get $get): string => self::paso($get, 3).' · ¿Cómo se vende y cómo llega?')
            ->icon('heroicon-o-table-cells')
            ->key('presentaciones')
            ->visible(fn (Get $get): bool => filled($get('tipo_producto_id')))
            ->schema([
                Grid::make(['default' => 1])
                    ->schema(fn (Get $get): array => self::casillasDePresentaciones($get('tipo_producto_id')))
                    ->key('checkboxes-atributos'),

                Grid::make(['default' => 1, 'md' => 2])
                    ->schema([
                        TextInput::make('ganancia')
                            ->label('Ganancia general')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(1000)
                            ->suffix('% sobre el costo')
                            ->placeholder('Ej. 20')
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'Con ganancia, el precio se calcula solo. Vale para todas las presentaciones, salvo la que tenga la suya.')
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                self::recalcularTodo($get, $set);
                            }),
                        Select::make('tasa_isv_general')
                            ->label('ISV')
                            ->options(self::OPCIONES_ISV)
                            ->selectablePlaceholder(false)
                            ->native(false)
                            ->default(fn (): string => self::tasaGeneral())
                            ->dehydrated(false)
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'Uno para todo el producto. La canasta básica va Exento.')
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                foreach (array_keys((array) ($get('matriz') ?? [])) as $clave) {
                                    $set("matriz.{$clave}.tasa_isv", $state);
                                }

                                self::recalcularTodo($get, $set);
                            }),
                    ]),

                Group::make(fn (Get $get): array => self::tablaDePrecios($get)),

                Toggle::make('mismo_precio')
                    ->label(fn (Get $get): string => 'Mismo precio para los '.count(self::ordenDeSabores((array) ($get('matriz') ?? []))).' sabores u olores')
                    ->helperText('Apagalo si un sabor cuesta distinto: en el paso de los códigos aparece el precio de cada sabor. El costo de la caja sale solo: el de la unidad × lo que trae.')
                    ->onColor('success')
                    ->default(true)
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        self::recalcularTodo($get, $set, precios: false);
                    })
                    ->visible(fn (Get $get): bool => count(self::ordenDeSabores((array) ($get('matriz') ?? []))) >= 2),
            ]);
    }

    /**
     * Las casillas de las presentaciones del tipo: la unidad, la caja, el
     * fardo… Los sabores no: van en el paso 2.
     *
     * @return list<CheckboxList>
     */
    private static function casillasDePresentaciones(mixed $tipoProductoId): array
    {
        if (! is_numeric($tipoProductoId)) {
            return [];
        }

        $tipo = TipoProducto::with('atributosDeVariante.valores')->find((int) $tipoProductoId);

        if (! $tipo instanceof TipoProducto) {
            return [];
        }

        $campos = [];

        foreach ($tipo->atributosDeVariante->reject(fn (Atributo $a): bool => $a->valores_libres) as $atributo) {
            $campos[] = CheckboxList::make("valores.{$atributo->id}")
                ->label('Marcá cada forma en que se vende o te llega')
                ->options($atributo->valores->pluck('valor', 'id')->all())
                ->columns(['default' => 2, 'sm' => 4, 'xl' => 5])
                ->gridDirection('row')
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set): void {
                    self::recalcularMatriz($get, $set);
                })
                ->dehydrated(false);
        }

        return $campos;
    }

    /**
     * La tabla del paso 3: encabezado y una fila por presentación.
     *
     * @return list<Component>
     */
    private static function tablaDePrecios(Get $get): array
    {
        $claves = self::filasDePrecios((array) ($get('matriz') ?? []));

        if ($claves === []) {
            return [];
        }

        $encabezado = [
            self::encabezado('Presentación'),
            self::encabezado('Trae', derecha: true),
            self::encabezado(CostoConIsv::etiqueta(), derecha: true),
            self::encabezado('Ganancia %', derecha: true),
            self::encabezado('Sugerido', derecha: true),
            self::encabezado('Precio de venta', derecha: true),
        ];

        return [self::tabla($encabezado, array_map(self::celdasDePrecio(...), $claves), 6, '40rem')];
    }

    /**
     * Una tabla con marco (6-dic-2026, "los textbox se ven como cortados"):
     * encabezado gris y una raya entre filas, cada fila en su cuadrícula. Con
     * muchas columnas se corre de lado DENTRO del marco; el relleno de cada
     * fila deja ver el borde completo de las casillas, que antes el
     * desplazamiento cortaba a la derecha y abajo.
     *
     * @param list<Component> $encabezado
     * @param list<list<Component>> $filas
     */
    private static function tabla(array $encabezado, array $filas, int $columnas, string $anchoMinimo): Group
    {
        $renglones = [
            // gap() explícito: el marco va sin espacio entre filas, y sin esto
            // las columnas lo heredaban y las casillas quedaban pegadas.
            Grid::make(['default' => $columnas])
                ->schema($encabezado)
                ->gap()
                ->dense()
                ->extraAttributes(['class' => 'rounded-t-xl bg-gray-50 px-4 py-2.5 dark:bg-white/5']),
        ];

        foreach ($filas as $fila) {
            $renglones[] = Grid::make(['default' => $columnas])
                ->schema($fila)
                ->gap()
                ->dense()
                ->extraAttributes(['class' => 'border-t border-gray-100 px-4 py-3 dark:border-white/5']);
        }

        return Group::make([
            Group::make($renglones)
                ->gap(false)
                ->extraAttributes(['style' => "min-width: {$anchoMinimo}"]),
        ])
            ->gap(false)
            ->extraAttributes(['class' => 'overflow-x-auto rounded-xl bg-white ring-1 ring-gray-950/10 dark:bg-white/5 dark:ring-white/10']);
    }

    /**
     * Las filas que se escriben en el paso 3: todas sin sabores; con sabores,
     * las del primero.
     *
     * @param array<int|string, mixed> $matriz
     *
     * @return list<int|string>
     */
    private static function filasDePrecios(array $matriz): array
    {
        $primero = self::ordenDeSabores($matriz)[0] ?? null;
        $claves = [];

        foreach ($matriz as $clave => $fila) {
            if (is_array($fila) && ($primero === null || self::idDeSabor($fila['variedad'] ?? null) === $primero)) {
                $claves[] = $clave;
            }
        }

        return $claves;
    }

    /**
     * Los sabores de la matriz, por id, en el orden en que aparecen. Sin ir a
     * la base: para contar y para saber cuál es el primero.
     *
     * @param array<int|string, mixed> $matriz
     *
     * @return list<int>
     */
    private static function ordenDeSabores(array $matriz): array
    {
        $ids = [];

        foreach ($matriz as $fila) {
            $id = is_array($fila) ? self::idDeSabor($fila['variedad'] ?? null) : null;

            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    private static function encabezado(string $texto, bool $derecha = false): Text
    {
        return self::textoDeCelda(new HtmlString(
            '<span class="block '.($derecha ? 'text-end' : '').' text-xs font-semibold text-gray-500 dark:text-gray-400">'.e($texto).'</span>'
        ));
    }

    /**
     * Un texto de tabla a lo ancho de su casilla: el de Filament es un
     * `<span>` que mide lo que su contenido, y los números alineados a la
     * derecha quedaban a la izquierda.
     */
    private static function textoDeCelda(string|Htmlable|Closure $contenido): Text
    {
        return Text::make($contenido)->extraAttributes(['class' => 'block w-full']);
    }

    private static function celdaDeTexto(string $html, bool $derecha = false, string $titulo = ''): HtmlString
    {
        return new HtmlString(
            '<span class="flex min-h-9 items-center '.($derecha ? 'justify-end' : '').' text-sm tabular-nums text-gray-700 dark:text-gray-300"'
            .($titulo !== '' ? ' title="'.e($titulo).'"' : '').'>'.$html.'</span>'
        );
    }

    /**
     * Una fila del paso 3. Cada campo apunta a su fila de la matriz.
     *
     * @return list<Component>
     */
    private static function celdasDePrecio(int|string $clave): array
    {
        $fila = "matriz.{$clave}";

        return [
            self::textoDeCelda(fn (Get $get): HtmlString => self::nombreDePresentacion((array) ($get('matriz') ?? []), (string) $clave)),

            Group::make([
                TextInput::make("{$fila}.factor_base")
                    ->label('Cuántas trae')
                    ->hiddenLabel()
                    ->numeric()
                    ->minValue(0.001)
                    ->placeholder('¿?')
                    // El sistema no adivina si la caja es de 12 o de 24.
                    ->required(fn (Get $get): bool => filled($get("{$fila}.base")))
                    ->validationMessages(['required' => '¿Cuántas trae?'])
                    ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                    ->dehydrated(false)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        self::recalcularTodo($get, $set);
                    })
                    ->visible(fn (Get $get): bool => filled($get("{$fila}.base"))),
                self::textoDeCelda(fn (Get $get): HtmlString => self::celdaDeTexto(
                    self::esPrincipalDe((array) ($get('matriz') ?? []), (string) $clave) ? '1' : 'aparte',
                    derecha: true,
                ))
                    ->visible(fn (Get $get): bool => blank($get("{$fila}.base"))),
            ]),

            /*
             * Con inventario el costo NO se escribe en los empaques: es el de
             * la unidad por lo que traen. La unidad con mercadería muestra el
             * promedio del inventario; sin mercadería, se escribe el inicial.
             *
             * 10-dic-2026: como viene en la factura, con ISV si el negocio
             * escribe así los costos. Se escribe en `costo_isv` y
             * `recalcularTodo` deja en `costo` el que se guarda, sin ISV.
             */
            Group::make([
                TextInput::make(Negocio::actual()->costoConIsv() ? "{$fila}.costo_isv" : "{$fila}.costo")
                    ->label(CostoConIsv::etiqueta())
                    ->hiddenLabel()
                    ->numeric()
                    ->minValue(0)
                    ->step('0.0001')
                    ->placeholder('0.00')
                    ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                    ->dehydrated(false)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        self::recalcularTodo($get, $set);
                    })
                    ->visible(fn (Get $get): bool => blank($get("{$fila}.base")) && ! (bool) $get("{$fila}.costo_fijo")),
                self::textoDeCelda(fn (Get $get): HtmlString => self::costoDeFila((array) ($get('matriz') ?? []), (string) $clave, (bool) $get('es_surtido')))
                    ->visible(fn (Get $get): bool => filled($get("{$fila}.base")) || (bool) $get("{$fila}.costo_fijo")),
            ]),

            TextInput::make("{$fila}.ganancia")
                ->label('Ganancia')
                ->hiddenLabel()
                ->numeric()
                ->minValue(0)
                ->maxValue(1000)
                ->placeholder(fn (Get $get): string => is_numeric($get('ganancia')) ? self::porcentaje((string) $get('ganancia')) : '—')
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->dehydrated(false)
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set): void {
                    self::recalcularTodo($get, $set);
                }),

            self::textoDeCelda(fn (Get $get, Component $component): HtmlString => self::sugeridoDeCelda($get, (string) $clave, $component)),

            Group::make([
                self::campoPrecio($clave),
                self::textoDeCelda(self::celdaDeTexto('<span class="text-gray-500 dark:text-gray-400">por sabor, abajo</span>', derecha: true))
                    ->visible(fn (Get $get): bool => ! self::precioEnElPaso3($get)),
            ]),
        ];
    }

    /**
     * El precio de una fila. En el paso 3 (todos los sabores) o, con «mismo
     * precio» apagado, en la casilla de cada sabor del paso 4.
     */
    private static function campoPrecio(int|string $clave, bool $delSabor = false): TextInput
    {
        /*
         * Texto con reglas de número, no `numeric()`: el campo numérico guarda
         * un número y el precio calculado se veía «16.5» en vez de «16.50».
         */
        return TextInput::make("matriz.{$clave}.precio_venta")
            ->label('Precio')
            ->hiddenLabel()
            // Lo que solo se compra no sale en caja: no lleva precio. En el
            // súper, con ganancia % el precio sale de la primera entrada
            // (14-dic-2026): se registra el producto sin costo todavía.
            ->required(fn (Get $get): bool => self::seVende($get, $clave) && ! (self::formularioSimple() && self::tieneGanancia($get, $clave)))
            ->validationMessages(['required' => 'Poné el precio o la ganancia %.'])
            ->inputMode('decimal')
            ->rules(['numeric', 'min:0'])
            ->placeholder($delSabor ? 'Precio' : '0.00')
            // En la columna angosta del paso 3 la «L» se comía el precio.
            ->prefix($delSabor ? 'L' : null)
            ->extraInputAttributes(['class' => 'text-right tabular-nums font-semibold'])
            ->dehydrated(false)
            ->live(onBlur: true)
            ->afterStateUpdated(function (Get $get, Set $set): void {
                self::recalcularTodo($get, $set, precios: false);
            })
            ->visible(fn (Get $get): bool => self::seVende($get, $clave) && ($delSabor ? ! self::precioEnElPaso3($get) : self::precioEnElPaso3($get)));
    }

    /** La suya o la del producto: con ganancia, el precio sale del costo. */
    private static function tieneGanancia(Get $get, int|string $clave): bool
    {
        return is_numeric($get("matriz.{$clave}.ganancia")) || is_numeric($get('ganancia'));
    }

    /** ¿La fila sale en caja? Sin la marca (formulario de siempre), sí. */
    private static function seVende(Get $get, int|string $clave): bool
    {
        return (bool) ($get("matriz.{$clave}.se_vende") ?? true);
    }

    /**
     * Sin sabores, o con «mismo precio», el precio se escribe en el paso 3.
     */
    private static function precioEnElPaso3(Get $get): bool
    {
        return self::mismoPrecio($get) || count(self::ordenDeSabores((array) ($get('matriz') ?? []))) < 2;
    }

    private static function mismoPrecio(Get $get): bool
    {
        return $get('mismo_precio') === null || (bool) $get('mismo_precio');
    }

    /**
     * «Unidad», «Caja»: la presentación sin el sabor. Sin sabores, la
     * principal lleva su etiqueta.
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function nombreDePresentacion(array $matriz, string $clave): HtmlString
    {
        $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];
        $nombre = is_string($fila['nombre'] ?? null) && $fila['nombre'] !== '' ? $fila['nombre'] : 'Única';

        if (is_numeric($fila['variedad'] ?? null)) {
            $nombre = str_contains($nombre, ' · ') ? Str::after($nombre, ' · ') : 'Única';
        }

        $etiqueta = ! self::conSabores($matriz) && self::esPrincipalDe($matriz, $clave) && count($matriz) > 1
            ? ' <span class="inline-flex items-center rounded-md bg-primary-50 px-1.5 py-0.5 text-xs font-medium text-primary-700 ring-1 ring-inset ring-primary-600/20 dark:bg-primary-400/10 dark:text-primary-300 dark:ring-primary-400/30">Principal</span>'
            : '';

        return new HtmlString('<span class="flex min-h-9 flex-wrap items-center gap-1.5 font-semibold text-gray-950 dark:text-white">'.e($nombre).$etiqueta.'</span>');
    }

    /**
     * ¿Es la que lleva la existencia? Con sabores, la unidad de cada sabor;
     * sin sabores, la primera que no es empaque de otra.
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function esPrincipalDe(array $matriz, string $clave): bool
    {
        $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];

        if (filled($fila['base'] ?? null)) {
            return false;
        }

        $sabor = self::idDeSabor($fila['variedad'] ?? null);

        foreach ($matriz as $indice => $otra) {
            if (is_array($otra) && blank($otra['base'] ?? null) && self::idDeSabor($otra['variedad'] ?? null) === $sabor) {
                return (string) $indice === $clave;
            }
        }

        return false;
    }

    /**
     * El costo de un empaque o el promedio, como texto: «L 360.00», con de
     * dónde sale al pasar el mouse («Unidad × 24»).
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function costoDeFila(array $matriz, string $clave, bool $esSurtido): HtmlString
    {
        $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];
        $tasa = is_numeric($fila['tasa_isv'] ?? null) ? (string) $fila['tasa_isv'] : self::tasaGeneral();
        $costo = CostoConIsv::paraMostrar(is_numeric($fila['costo'] ?? null) ? (string) $fila['costo'] : '0', $tasa);
        $base = is_scalar($fila['base'] ?? null) ? (string) $fila['base'] : '';
        $nombreBase = 'la principal';

        foreach ($matriz as $otra) {
            if ($base !== '' && is_array($otra) && (string) ($otra['clave'] ?? '') === $base && is_string($otra['nombre'] ?? null) && $otra['nombre'] !== '') {
                $nombreBase = $otra['nombre'];
            }
        }

        $origen = match (true) {
            $base !== '' => $nombreBase.' × '.Cantidad::formatear(is_numeric($fila['factor_base'] ?? null) ? (string) $fila['factor_base'] : '0'),
            $esSurtido   => 'Lo que trae la caja',
            default      => 'Promedio del inventario',
        };

        return self::celdaDeTexto('<span class="whitespace-nowrap font-semibold text-gray-950 dark:text-white">'.e(Dinero::formatearCosto($costo)).'</span>', derecha: true, titulo: $origen);
    }

    /**
     * El sugerido de la fila: «✓ L 18.00» si el precio ya es ese, o un botón
     * con el monto que lo pasa al precio. En rojo si el precio quedó por
     * debajo: se está comiendo la ganancia.
     */
    private static function sugeridoDeCelda(Get $get, string $clave, Component $component): HtmlString
    {
        $fila = (array) ($get("matriz.{$clave}") ?? []);
        $costo = $fila['costo'] ?? null;
        $ganancia = is_numeric($fila['ganancia'] ?? null) ? $fila['ganancia'] : $get('ganancia');

        if (! is_numeric($costo) || Dinero::comparar((string) $costo, '0') <= 0 || ! is_numeric($ganancia)) {
            return self::celdaDeTexto('<span class="text-gray-400" title="Falta el costo o la ganancia">—</span>', derecha: true);
        }

        $tasa = is_numeric($fila['tasa_isv'] ?? null) ? (string) $fila['tasa_isv'] : self::tasaGeneral();
        $sugerido = PrecioSugeridoService::precioPara((string) $costo, (string) $ganancia, $tasa);
        $precio = $fila['precio_venta'] ?? null;
        $texto = e(Dinero::formatear($sugerido));

        if (is_numeric($precio) && Dinero::comparar((string) $precio, $sugerido) === 0) {
            return self::celdaDeTexto('<span class="font-medium text-success-600 dark:text-success-400" title="El precio ya es el sugerido">✓ '.$texto.'</span>', derecha: true);
        }

        $debajo = is_numeric($precio) && Dinero::comparar((string) $precio, $sugerido) < 0;
        $color = $debajo
            ? 'text-danger-600 ring-danger-600/30 hover:bg-danger-50 dark:text-danger-400 dark:hover:bg-danger-400/10'
            : 'text-gray-700 ring-gray-950/10 hover:bg-gray-50 dark:text-gray-200 dark:ring-white/15 dark:hover:bg-white/5';
        $ruta = e($component->getContainer()->getStatePath().'.matriz.'.$clave.'.precio_venta');
        $titulo = $debajo ? 'El precio está por debajo: se come la ganancia. Clic para usar el sugerido.' : 'Clic para usar este precio';

        return self::celdaDeTexto(
            '<button type="button" title="'.e($titulo).'" '
            .'x-on:click="$wire.set(\''.$ruta.'\', \''.e($sugerido).'\')" '
            .'class="inline-flex items-center rounded-md px-2 py-1 text-sm font-semibold tabular-nums ring-1 ring-inset transition '.$color.'">'
            .$texto.'</button>',
            derecha: true,
        );
    }

    /**
     * Después de escribir en el paso 3: los otros sabores toman lo de la
     * presentación (cuántas trae, el costo inicial, la ganancia y, con «mismo
     * precio», el precio); los empaques cuestan lo que traen; y lo que va
     * por ganancia % sigue a su costo.
     *
     * Con `$precios` en false (se escribió un precio a mano) no se recalcula
     * por ganancia: el precio escrito manda, y el sugerido lo marca.
     */
    private static function recalcularTodo(Get $get, Set $set, bool $precios = true): void
    {
        /** @var array<int|string, mixed> $filas */
        $filas = self::costosSinIsv((array) ($get('matriz') ?? []));
        $mismo = self::mismoPrecio($get);

        $filas = self::alinearSabores($filas, $mismo);

        foreach (self::costosDeEmpaques($filas) as $clave => $costo) {
            if (is_array($filas[$clave] ?? null)) {
                $filas[$clave]['costo'] = $costo;
            }
        }

        if ($precios) {
            $general = $get('ganancia');

            foreach ($filas as $clave => $fila) {
                if (! is_array($fila)) {
                    continue;
                }

                $costo = $fila['costo'] ?? null;
                $suya = is_numeric($fila['ganancia'] ?? null) ? $fila['ganancia'] : $general;

                if (! is_numeric($costo) || Dinero::comparar((string) $costo, '0') <= 0 || ! is_numeric($suya)) {
                    continue;
                }

                $tasa = is_numeric($fila['tasa_isv'] ?? null) ? (string) $fila['tasa_isv'] : self::tasaGeneral();
                $filas[$clave]['precio_venta'] = PrecioSugeridoService::precioPara((string) $costo, (string) $suya, $tasa);
            }

            // El de cada sabor sale de su costo; con «mismo precio», manda el primero.
            $filas = self::alinearSabores($filas, $mismo);
        }

        // El costo de cada empaque, como se escribe: con ISV (14-dic-2026).
        if (Negocio::actual()->costoConIsv()) {
            foreach ($filas as $clave => $fila) {
                if (! is_array($fila) || blank($fila['base'] ?? null) || ! is_numeric($fila['factor_base'] ?? null) || Dinero::comparar((string) $fila['factor_base'], '0', Cantidad::ESCALA) <= 0) {
                    continue;
                }

                $tasa = is_numeric($fila['tasa_isv'] ?? null) ? (string) $fila['tasa_isv'] : self::tasaGeneral();
                $filas[$clave]['costo_isv'] = is_numeric($fila['costo'] ?? null) && Dinero::comparar((string) $fila['costo'], '0') > 0
                    ? Dinero::redondear(CostoConIsv::paraMostrar((string) $fila['costo'], $tasa))
                    : null;
            }
        }

        $set('matriz', $filas);
    }

    /**
     * El costo escrito con ISV (`costo_isv`) pasa a `costo`, sin ISV, con la
     * tasa de su fila (10-dic-2026). Solo en las filas donde se escribe: la
     * unidad sin mercadería. Cambiar el ISV vuelve a pasar por acá, así que
     * el exento se queda con el costo escrito.
     *
     * @param array<int|string, mixed> $filas
     *
     * @return array<int|string, mixed>
     */
    private static function costosSinIsv(array $filas): array
    {
        if (! Negocio::actual()->costoConIsv()) {
            return $filas;
        }

        foreach ($filas as $clave => $fila) {
            if (! is_array($fila) || ! array_key_exists('costo_isv', $fila) || filled($fila['base'] ?? null) || (bool) ($fila['costo_fijo'] ?? false)) {
                continue;
            }

            $tasa = is_numeric($fila['tasa_isv'] ?? null) ? (string) $fila['tasa_isv'] : self::tasaGeneral();
            $filas[$clave]['costo'] = is_numeric($fila['costo_isv']) ? CostoConIsv::paraGuardar($fila['costo_isv'], $tasa) : null;
        }

        return $filas;
    }

    /**
     * Lo que escribe la dueña en la presentación del PRIMER sabor lo toman
     * los demás: cuántas trae la caja, la ganancia, el costo inicial (no el
     * promedio de quien ya tiene mercadería) y, con «mismo precio», el
     * precio. El código no: cada sabor trae el suyo.
     *
     * @param array<int|string, mixed> $filas
     *
     * @return array<int|string, mixed>
     */
    private static function alinearSabores(array $filas, bool $precio): array
    {
        $primero = self::ordenDeSabores($filas)[0] ?? null;

        if ($primero === null) {
            return $filas;
        }

        $modelo = [];

        foreach ($filas as $fila) {
            if (is_array($fila) && self::idDeSabor($fila['variedad'] ?? null) === $primero) {
                $modelo[self::clavePresentacion((array) ($fila['valores'] ?? []), $fila['variedad'])] = $fila;
            }
        }

        foreach ($filas as $clave => $fila) {
            if (! is_array($fila) || self::idDeSabor($fila['variedad'] ?? null) === $primero) {
                continue;
            }

            $igual = $modelo[self::clavePresentacion((array) ($fila['valores'] ?? []), $fila['variedad'] ?? null)] ?? null;

            if ($igual === null) {
                continue;
            }

            if (filled($fila['base'] ?? null)) {
                $filas[$clave]['factor_base'] = $igual['factor_base'] ?? null;
            } elseif (! (bool) ($fila['costo_fijo'] ?? false) && is_numeric($igual['costo'] ?? null)) {
                $filas[$clave]['costo'] = $igual['costo'];

                if (array_key_exists('costo_isv', $igual)) {
                    $filas[$clave]['costo_isv'] = $igual['costo_isv'];
                }
            }

            $filas[$clave]['ganancia'] = $igual['ganancia'] ?? null;

            if ($precio) {
                $filas[$clave]['precio_venta'] = $igual['precio_venta'] ?? null;
            }
        }

        return $filas;
    }

    /**
     * PASO 4: los códigos. Con sabores, una fila por sabor y una columna por
     * presentación; sin sabores, una fila. Abajo, la caja surtida.
     */
    private static function seccionCodigos(): Section
    {
        return Section::make(fn (Get $get): string => self::paso($get, 4).' · Códigos de barras'
            .(count(self::ordenDeSabores((array) ($get('matriz') ?? []))) >= 2 ? ' de cada sabor' : ''))
            ->description('Escaneá uno tras otro: al leer el código, el cursor salta solo a la casilla siguiente. La presentación que no trae código propio se deja vacía: al escanear el de su unidad, la caja pregunta cuál.')
            ->icon('heroicon-o-qr-code')
            // El salto del lector recorre las casillas de este recuadro.
            ->extraAttributes(['data-codigos' => 'si'])
            ->visible(fn (Get $get): bool => filled($get('tipo_producto_id')) && filled($get('matriz')))
            ->schema(fn (Get $get): array => [...self::tablaDeCodigos($get), ...self::camposDeCajaSurtida()]);
    }

    /**
     * Al leer un código el lector manda Enter: en vez de guardar el
     * formulario, pasa a la casilla siguiente (§9.F5).
     *
     * @return array<string, string>
     */
    private static function atributosDeEscaneo(): array
    {
        return [
            'data-codigo'                => 'si',
            'class'                      => 'font-mono text-sm',
            'x-on:keydown.enter.prevent' => '(c => { if (! c) return; const t = [...c.querySelectorAll(\'input[data-codigo]\')]; const s = t[t.indexOf($el) + 1]; if (s) { s.focus(); s.select(); } })($el.closest(\'[data-codigos]\'))',
        ];
    }

    /**
     * El código del producto sin sabores: el de la unidad. Las demás
     * presentaciones lo comparten si no traen el suyo.
     */
    private static function campoCodigoDelProducto(): TextInput
    {
        return TextInput::make('codigo_producto')
            ->label(fn (Get $get): string => (bool) $get('es_surtido') ? 'Código de la caja' : 'Código de barras')
            ->maxLength(64)
            ->placeholder('Escaneá el código')
            ->dehydrated(false)
            ->extraInputAttributes(self::atributosDeEscaneo())
            ->rule(fn (Get $get, ?Producto $record): Closure => self::reglaDeCodigoDelProducto($get, $record));
    }

    /**
     * @return list<Component>
     */
    private static function tablaDeCodigos(Get $get): array
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);
        $sabores = self::saboresDe($matriz);
        $columnas = self::columnasDeCodigos($matriz);

        $principal = $sabores === [] ? self::indicePrincipal($matriz) : null;

        // Un solo código: el del producto, con su nombre.
        if ($sabores === [] && count($columnas) <= 1) {
            return [
                self::campoCodigoDelProducto()->prefixIcon('heroicon-o-qr-code'),
                self::interruptorDeOtrosCodigos(),
                ...($principal !== null ? [self::campoOtrosCodigos($principal)->hiddenLabel(false)] : []),
            ];
        }

        $encabezado = [self::encabezado($sabores === [] ? '' : 'Sabor')];

        foreach ($columnas as $columna) {
            $encabezado[] = self::textoDeCelda(fn (Get $get): HtmlString => new HtmlString(
                '<span class="block text-xs font-semibold text-gray-500 dark:text-gray-400">'
                .e(self::tituloDeColumna((array) ($get('matriz') ?? []), (string) $columna['muestra'])).'</span>'
            ));
        }

        $filas = [];

        if ($sabores === []) {
            $fila = [self::textoDeCelda(self::celdaDeTexto('<span class="font-semibold text-gray-950 dark:text-white">Código</span>'))];

            foreach ($columnas as $columna) {
                $fila[] = $columna['principal']
                    ? Group::make([
                        self::campoCodigoDelProducto()->hiddenLabel(),
                        ...($principal !== null ? [self::campoOtrosCodigos($principal)] : []),
                    ])->dense()
                    : self::celdaDeCodigo($columna['muestra'], conPrecio: false);
            }

            $filas[] = $fila;
        } else {
            foreach ($sabores as $id => $nombre) {
                $fila = [self::textoDeCelda(self::celdaDeTexto('<span class="font-semibold text-gray-950 dark:text-white">'.e($nombre).'</span>'))];

                foreach (array_keys($columnas) as $presentacion) {
                    $clave = self::claveDeSabor($matriz, $id, (string) $presentacion);
                    $fila[] = $clave === null
                        ? self::textoDeCelda(self::celdaDeTexto('—'))
                        : self::celdaDeCodigo($clave, conPrecio: true);
                }

                $filas[] = $fila;
            }
        }

        return [
            self::tabla($encabezado, $filas, count($columnas) + 1, (8 + 11 * count($columnas)).'rem'),
            self::interruptorDeOtrosCodigos(),
        ];
    }

    /**
     * "Hay botellas que tienen código distinto" (6-dic-2026): el mismo
     * producto llega con otra etiqueta, de otro lote u otro proveedor. Al
     * encenderlo, debajo de cada código sale dónde escanear los otros.
     */
    private static function interruptorDeOtrosCodigos(): Toggle
    {
        return Toggle::make('otros_codigos')
            ->label('Trae más de un código')
            ->helperText('El mismo producto con otra etiqueta (otro lote u otro proveedor). Escaneá los otros debajo de su código: todos venden y reciben lo mismo.')
            ->dehydrated(false)
            ->live();
    }

    /**
     * Los otros códigos de una casilla: se escanean uno tras otro (el Enter
     * del lector agrega cada uno). Con alguno ya guardado, se ven aunque el
     * interruptor esté apagado: un código escondido no se puede revisar.
     */
    private static function campoOtrosCodigos(int|string $clave): TagsInput
    {
        return TagsInput::make("matriz.{$clave}.codigos_extra")
            ->label('Otros códigos')
            ->hiddenLabel()
            ->placeholder('Otro código')
            ->prefixIcon('heroicon-m-plus')
            ->dehydrated(false)
            ->visible(fn (Get $get): bool => (bool) $get('otros_codigos') || filled($get("matriz.{$clave}.codigos_extra")))
            ->rule(fn (Get $get): Closure => self::reglaDeOtrosCodigos($get, (string) $clave));
    }

    /**
     * §9.F2 en los otros códigos: no repiten el principal de la casilla ni
     * ningún otro de este producto, y no son de otro producto.
     *
     * No exigen principal: uno que se borra baja a «otro código» y la
     * casilla queda sin principal; exigirlo trabaría el próximo guardado.
     */
    private static function reglaDeOtrosCodigos(Get $get, string $clave): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get, $clave): void {
            if (! is_array($value) || $value === []) {
                return;
            }

            /** @var array<int|string, mixed> $matriz */
            $matriz = (array) ($get('matriz') ?? []);
            $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];
            $esDelProducto = ! self::conSabores($matriz) && (string) self::indicePrincipal($matriz) === $clave;
            $suyo = $esDelProducto ? $get('codigo_producto') : ($fila['codigo'] ?? null);
            $suyo = is_string($suyo) ? CodigoBarras::normalizar($suyo) : '';

            $deOtras = self::codigosDelFormulario($get, sinLaCasilla: $clave);
            $varianteId = $fila['variante_id'] ?? null;

            foreach ($value as $otro) {
                $codigo = is_scalar($otro) ? CodigoBarras::normalizar((string) $otro) : '';

                if ($codigo === '') {
                    continue;
                }

                if ($suyo !== '' && $codigo === $suyo) {
                    $fail("El {$codigo} ya es el código principal de esta casilla.");

                    return;
                }

                if (in_array($codigo, $deOtras, true)) {
                    $fail("El {$codigo} ya está en otra casilla de este producto.");

                    return;
                }

                $mensaje = app(CodigosDeBarraService::class)->conflicto($codigo, is_numeric($varianteId) ? (int) $varianteId : null);

                if ($mensaje !== null) {
                    $fail($mensaje);

                    return;
                }
            }
        };
    }

    /**
     * Todos los códigos escritos en el formulario, normalizados: el del
     * producto, el de cada casilla, los otros de cada una y el de la caja
     * surtida. Sin los de la casilla `$sinLaCasilla`.
     *
     * @return list<string>
     */
    private static function codigosDelFormulario(Get $get, ?string $sinLaCasilla = null): array
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);
        $conSabores = self::conSabores($matriz);
        $principal = $conSabores ? null : self::indicePrincipal($matriz);
        $codigos = [];

        foreach ($matriz as $indice => $fila) {
            if (! is_array($fila) || (string) $indice === $sinLaCasilla) {
                continue;
            }

            $propio = $principal !== null && (string) $indice === (string) $principal ? $get('codigo_producto') : ($fila['codigo'] ?? null);
            $codigos[] = is_string($propio) ? CodigoBarras::normalizar($propio) : '';

            foreach (is_array($fila['codigos_extra'] ?? null) ? $fila['codigos_extra'] : [] as $otro) {
                $codigos[] = is_scalar($otro) ? CodigoBarras::normalizar((string) $otro) : '';
            }
        }

        $surtida = (bool) $get('surtida_activa') ? $get('surtida_codigo') : null;
        $codigos[] = is_string($surtida) ? CodigoBarras::normalizar($surtida) : '';

        return array_values(array_filter($codigos, static fn (string $c): bool => $c !== ''));
    }

    /**
     * ¿El código está entre los otros códigos de alguna casilla?
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function esOtroCodigo(array $matriz, string $codigo): bool
    {
        foreach ($matriz as $fila) {
            foreach (is_array($fila) && is_array($fila['codigos_extra'] ?? null) ? $fila['codigos_extra'] : [] as $otro) {
                if (is_scalar($otro) && CodigoBarras::normalizar((string) $otro) === $codigo) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Las presentaciones que van de columna: [presentación => muestra, es la
     * principal]. Con sabores, las del primero.
     *
     * @param array<int|string, mixed> $matriz
     *
     * @return array<string, array{muestra: int|string, principal: bool}>
     */
    private static function columnasDeCodigos(array $matriz): array
    {
        $columnas = [];

        foreach (self::filasDePrecios($matriz) as $clave) {
            $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];
            $presentacion = self::clavePresentacion((array) ($fila['valores'] ?? []), $fila['variedad'] ?? null);

            $columnas[$presentacion] ??= ['muestra' => $clave, 'principal' => self::esPrincipalDe($matriz, (string) $clave)];
        }

        return $columnas;
    }

    /**
     * «Unidad», «Caja de 24».
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function tituloDeColumna(array $matriz, string $clave): string
    {
        $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];
        $nombre = strip_tags((string) self::nombreDePresentacion([$clave => $fila], $clave));

        if (filled($fila['base'] ?? null) && is_numeric($fila['factor_base'] ?? null)) {
            $nombre .= ' de '.Cantidad::formatear((string) $fila['factor_base']);
        }

        return trim($nombre);
    }

    /**
     * La fila de un sabor en una presentación.
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function claveDeSabor(array $matriz, int $sabor, string $presentacion): int|string|null
    {
        foreach ($matriz as $clave => $fila) {
            if (is_array($fila) && self::idDeSabor($fila['variedad'] ?? null) === $sabor
                && self::clavePresentacion((array) ($fila['valores'] ?? []), $fila['variedad']) === $presentacion) {
                return $clave;
            }
        }

        return null;
    }

    /**
     * La casilla de un código; con «mismo precio» apagado, el precio del
     * sabor debajo.
     */
    private static function celdaDeCodigo(int|string $clave, bool $conPrecio): Group
    {
        $campos = [
            TextInput::make("matriz.{$clave}.codigo")
                ->label('Código')
                ->hiddenLabel()
                ->maxLength(64)
                // Sin código propio se escanea el de la unidad y se elige el fardo.
                ->placeholder(fn (Get $get): string => blank($get("matriz.{$clave}.base")) ? 'Escaneá el código' : 'Usa el de la unidad')
                ->extraInputAttributes(self::atributosDeEscaneo())
                ->dehydrated(false)
                ->rule(fn (Get $get): Closure => self::reglaDeCodigoDeCelda($get, (string) $clave)),
        ];

        $campos[] = self::campoOtrosCodigos($clave);

        if ($conPrecio) {
            $campos[] = self::campoPrecio($clave, delSabor: true);
        }

        return Group::make($campos)->dense();
    }

    /**
     * §9.F2 en cada casilla de código: el mismo que su unidad es «sin código
     * propio»; uno que ya tiene otra casilla u otro producto se rechaza
     * diciendo cuál, antes de guardar.
     */
    private static function reglaDeCodigoDeCelda(Get $get, string $clave): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get, $clave): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            $codigo = CodigoBarras::normalizar($value);
            /** @var array<int|string, mixed> $matriz */
            $matriz = (array) ($get('matriz') ?? []);
            $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];
            $conSabores = self::conSabores($matriz);
            $delProducto = $get('codigo_producto');
            $delProducto = ! $conSabores && is_string($delProducto) ? CodigoBarras::normalizar($delProducto) : '';

            if (filled($fila['base'] ?? null)) {
                $deLaBase = $delProducto;

                foreach ($matriz as $otra) {
                    if ($conSabores && is_array($otra) && (string) ($otra['clave'] ?? '') === (string) $fila['base']) {
                        $deLaBase = is_string($otra['codigo'] ?? null) ? CodigoBarras::normalizar($otra['codigo']) : '';
                    }
                }

                if ($deLaBase !== '' && $deLaBase === $codigo) {
                    return;
                }
            }

            if ($delProducto !== '' && $delProducto === $codigo) {
                $fail('Ese es el código de la unidad.');

                return;
            }

            if (self::esOtroCodigo($matriz, $codigo)) {
                $fail('Ese código está entre los otros códigos: quitalo de ahí primero.');

                return;
            }

            $principal = $conSabores ? null : self::indicePrincipal($matriz);

            foreach ($matriz as $indice => $otra) {
                // Sin sabores, el código de la principal es el del producto.
                if (! is_array($otra) || (string) $indice === $clave || ($principal !== null && (string) $indice === (string) $principal)) {
                    continue;
                }

                if (is_string($otra['codigo'] ?? null) && CodigoBarras::normalizar($otra['codigo']) === $codigo) {
                    $fail('Ese código ya está en otra casilla de este producto.');

                    return;
                }
            }

            $varianteId = $fila['variante_id'] ?? null;
            $mensaje = app(CodigosDeBarraService::class)->conflicto($codigo, is_numeric($varianteId) ? (int) $varianteId : null);

            if ($mensaje !== null) {
                $fail($mensaje);
            }
        };
    }

    /**
     * A LA DERECHA, «ASÍ QUEDA»: lo que se cargó, dicho como se va a usar en
     * la caja, al recibir mercadería y en las existencias. Se revisa antes de
     * guardar; lo que falta (un sabor sin código, un precio) se ve ahí.
     */
    private static function seccionAsiQueda(): Section
    {
        return Section::make('Así queda')
            ->icon('heroicon-o-eye')
            ->visible(fn (Get $get): bool => ! (bool) $get('es_surtido') && filled($get('matriz')))
            ->schema([
                Text::make(fn (Get $get): HtmlString => self::asiQueda($get)),
            ]);
    }

    /**
     * «Así queda» con tarjetas (6-dic-2026, "se ve feo, solo texto"): una
     * tarjeta por sabor con cada presentación, su precio y su código; la caja
     * surtida en su recuadro punteado; y cómo se vende, se recibe y se cuenta,
     * en tres renglones con su ícono. Lo que falta (un código, un precio) sale
     * en ámbar o en rojo ahí mismo.
     */
    private static function asiQueda(Get $get): HtmlString
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);
        $sabores = self::saboresDe($matriz);
        $conSabores = $sabores !== [];
        $principal = $conSabores ? null : self::indicePrincipal($matriz);

        /** @var array<string, list<string>> $tarjetas renglones por sabor ('' sin sabores) */
        $tarjetas = [];
        $codigos = 0;
        $hayOtros = false;
        $sinCodigo = false;
        $unidad = null;
        /** @var list<string> $avisos con pérdida o más caro que sueltas (14-dic-2026) */
        $avisos = [];
        $precioPorClave = [];

        foreach ($matriz as $fila) {
            if (is_array($fila) && isset($fila['clave'])) {
                $precioPorClave[(string) $fila['clave']] = $fila['precio_venta'] ?? null;
            }
        }

        foreach ($matriz as $clave => $fila) {
            if (! is_array($fila) || ! (bool) ($fila['activo'] ?? true)) {
                continue;
            }

            $sabor = $conSabores && is_numeric($fila['variedad'] ?? null) ? ($sabores[(int) $fila['variedad']] ?? '') : '';
            $presentacion = strip_tags((string) self::nombreDePresentacion([(string) $clave => $fila], (string) $clave));
            $esEmpaque = filled($fila['base'] ?? null);
            $codigo = ! $conSabores && $principal !== null && (string) $clave === (string) $principal ? $get('codigo_producto') : ($fila['codigo'] ?? null);
            $codigo = is_string($codigo) ? trim($codigo) : '';
            $otros = array_values(array_filter(
                array_map(static fn (mixed $c): string => is_scalar($c) ? trim((string) $c) : '', is_array($fila['codigos_extra'] ?? null) ? $fila['codigos_extra'] : []),
                static fn (string $c): bool => $c !== '',
            ));
            $codigos += ($codigo !== '' ? 1 : 0) + count($otros);
            $hayOtros = $hayOtros || $otros !== [];

            if (! $esEmpaque) {
                $unidad ??= $presentacion;
                $sinCodigo = $sinCodigo || ($codigo === '' && $otros === []);
            }

            $trae = $esEmpaque && is_numeric($fila['factor_base'] ?? null)
                ? ' <span class="font-normal normal-case text-gray-500 dark:text-gray-400">de '.e(Cantidad::formatear((string) $fila['factor_base'])).'</span>'
                : '';

            $chip = match (true) {
                $codigo !== '' => self::chip(e($codigo), 'bg-gray-100 font-mono text-gray-700 dark:bg-white/10 dark:text-gray-200'),
                $otros !== []  => '',
                $esEmpaque     => self::chip('sin código propio', 'bg-gray-50 text-gray-500 ring-1 ring-inset ring-gray-950/5 dark:bg-white/5 dark:text-gray-400', 'Al escanear el de la unidad, la caja pregunta cuál'),
                default        => self::chip('sin código', 'bg-warning-50 text-warning-700 ring-1 ring-inset ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400', 'Se vende buscándolo por nombre'),
            };

            // Los otros códigos (6-dic-2026): con contorno, y venden lo mismo.
            foreach ($otros as $otro) {
                $chip .= self::chip('+ '.e($otro), 'bg-white font-mono text-gray-600 ring-1 ring-inset ring-gray-950/10 dark:bg-white/5 dark:text-gray-300 dark:ring-white/10', 'Otro código: vende y recibe lo mismo');
            }

            // Con pérdida o más caro que sueltas (14-dic-2026): avisa, no frena.
            $tasaFila = is_numeric($fila['tasa_isv'] ?? null) ? (string) $fila['tasa_isv'] : self::tasaGeneral();
            $deQuien = ($sabor !== '' ? $sabor.' · ' : '').$presentacion;
            $perdida = AvisosDePrecio::conPerdida($fila['precio_venta'] ?? null, $fila['costo'] ?? null, $tasaFila);
            $masCara = $esEmpaque
                ? AvisosDePrecio::masCaraQueSueltas($fila['precio_venta'] ?? null, $fila['factor_base'] ?? null, $precioPorClave[(string) $fila['base']] ?? null, $deQuien)
                : null;

            // Solo se compra (14-dic-2026): no sale en caja, no lleva precio.
            $soloCompra = ! (bool) ($fila['se_vende'] ?? true);

            if ($soloCompra) {
                $perdida = null;
                $masCara = null;
                $chip .= self::chip('solo se compra', 'bg-gray-100 text-gray-600 dark:bg-white/10 dark:text-gray-300', 'No sale en caja: se recibe en Entradas como lo que trae');
            }

            if ($perdida !== null) {
                $chip .= self::chip('con pérdida', 'bg-danger-50 text-danger-700 ring-1 ring-inset ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400', $perdida);
                $avisos[] = "{$deQuien}: {$perdida}";
            }

            if ($masCara !== null) {
                $chip .= self::chip('más caro que sueltas', 'bg-warning-50 text-warning-700 ring-1 ring-inset ring-warning-600/20 dark:bg-warning-400/10 dark:text-warning-400', $masCara);
                $avisos[] = $masCara;
            }

            $tarjetas[$sabor][] = '<li class="flex flex-wrap items-center gap-x-2 gap-y-1 px-3 py-2">'
                .'<span class="min-w-0 flex-1 text-xs font-semibold uppercase tracking-wide text-gray-600 dark:text-gray-300">'.e($presentacion).$trae.'</span>'
                .($soloCompra ? '' : '<span class="text-sm font-semibold tabular-nums text-gray-950 dark:text-white">'.self::precioDeTarjeta($fila['precio_venta'] ?? null).'</span>')
                .$chip
                .'</li>';
        }

        $html = '';

        foreach ($tarjetas as $sabor => $renglones) {
            $html .= '<div class="overflow-hidden rounded-xl ring-1 ring-gray-950/10 dark:ring-white/10">'
                .'<div class="flex items-center gap-2 bg-gray-50 px-3 py-2 dark:bg-white/5">'
                .'<span class="text-primary-600 dark:text-primary-400">'.svg($conSabores ? 'heroicon-m-swatch' : 'heroicon-m-cube', 'size-4')->toHtml().'</span>'
                .'<span class="text-sm font-semibold text-gray-950 dark:text-white">'.($sabor !== '' ? e((string) $sabor) : 'Presentaciones').'</span></div>'
                .'<ul class="divide-y divide-gray-100 dark:divide-white/5">'.implode('', $renglones).'</ul></div>';
        }

        $caja = self::cajaSurtidaDe([
            'matriz'         => $matriz,
            'surtida_activa' => $get('surtida_activa'),
            'surtida_codigo' => $get('surtida_codigo'),
            'surtida_precio' => $get('surtida_precio'),
            'surtida_trae'   => $get('surtida_trae'),
        ]);

        if ($caja['activa']) {
            $partes = [];
            $total = '0';

            foreach ($caja['trae'] as $sabor => $cantidad) {
                if (is_numeric($cantidad) && Dinero::comparar((string) $cantidad, '0', Cantidad::ESCALA) > 0 && isset($sabores[(int) $sabor])) {
                    $partes[] = e(Cantidad::formatear((string) $cantidad).' '.$sabores[(int) $sabor]);
                    $total = Dinero::sumar($total, (string) $cantidad);
                }
            }

            $codigo = is_string($caja['codigo']) ? trim($caja['codigo']) : '';
            $codigos += $codigo !== '' ? 1 : 0;

            $html .= '<div class="space-y-1.5 rounded-xl border border-dashed border-primary-300 bg-primary-50/50 px-3 py-2.5 dark:border-primary-400/40 dark:bg-primary-400/5">'
                .'<div class="flex items-center gap-2">'
                .'<span class="text-primary-600 dark:text-primary-400">'.svg('heroicon-m-squares-2x2', 'size-4')->toHtml().'</span>'
                .'<span class="min-w-0 flex-1 text-sm font-semibold text-gray-950 dark:text-white">Caja surtida de '.e(Cantidad::formatear($total)).'</span>'
                .'<span class="text-sm font-semibold tabular-nums text-gray-950 dark:text-white">'.self::precioDeTarjeta($caja['precio']).'</span>'
                .'</div>'
                .'<div class="flex flex-wrap items-center gap-x-2 gap-y-1">'
                .'<span class="min-w-0 flex-1 text-xs text-gray-600 dark:text-gray-400">Lo normal: '.($partes === [] ? '¿qué trae?' : implode(' · ', $partes)).'</span>'
                .($codigo !== '' ? self::chip(e($codigo), 'bg-white font-mono text-gray-700 ring-1 ring-inset ring-gray-950/10 dark:bg-white/10 dark:text-gray-200') : self::chip('sin código', 'bg-warning-50 text-warning-700 ring-1 ring-inset ring-warning-600/20'))
                .'</div></div>';
        }

        $cuantos = count($sabores);
        $presentaciones = count(self::columnasDeCodigos($matriz));
        $unidad = mb_strtolower($unidad ?? 'unidad');

        $alVender = $conSabores
            ? 'Cada código saca de su sabor: la unidad, una; la caja, lo que trae. La caja sin código propio: se escanea la unidad y la caja pregunta cuál.'
            : 'El código de la '.e($unidad).' saca una; el de un empaque, lo que trae. El empaque sin código propio: se escanea el de la '.e($unidad).' y la caja pregunta cuál.';
        $alVender .= $hayOtros ? ' Los otros códigos (+) venden lo mismo que el suyo.' : '';
        $alVender .= $sinCodigo ? ' <span class="text-warning-600 dark:text-warning-400">Lo que no tiene código se vende buscándolo por nombre.</span>' : '';

        $alComprar = $conSabores
            ? 'Cualquier caja —de un sabor o surtida— pregunta qué traía, con lo normal ya puesto: si vino solo de un sabor, se marca ahí. Lo suelto: <b class="font-mono">24*</b> y el código.'
            : 'Cada empaque entra como lo que trae, contado por '.e($unidad).'. Lo suelto: <b class="font-mono">24*</b> y el código.';

        $existencias = $conSabores
            ? ($cuantos === 1 ? '1 renglón' : "{$cuantos} renglones, uno por sabor").' ('.e(implode(', ', $sabores)).'), contados por '.e($unidad).'. Las cajas no tienen estante propio: descuentan del sabor.'
            : 'Una sola, en '.e($unidad).'. Las demás presentaciones descuentan de ahí.';

        $paso = static fn (string $icono, string $titulo, string $texto): string => '<div class="flex gap-3">'
            .'<span class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary-50 text-primary-600 dark:bg-primary-400/10 dark:text-primary-400">'.svg($icono, 'size-4')->toHtml().'</span>'
            .'<div class="min-w-0"><p class="text-sm font-semibold text-gray-950 dark:text-white">'.$titulo.'</p>'
            .'<p class="mt-0.5 text-sm text-gray-600 dark:text-gray-400">'.$texto.'</p></div></div>';

        $cifra = static fn (int $numero, string $texto): string => '<div class="rounded-lg bg-gray-50 px-1 py-2.5 dark:bg-white/5">'
            .'<div class="text-xl font-bold tabular-nums text-gray-950 dark:text-white">'.$numero.'</div>'
            .'<div class="text-[11px] leading-tight text-gray-600 dark:text-gray-400">'.$texto.'</div></div>';

        $cifras = ($conSabores ? $cifra($cuantos, $cuantos === 1 ? 'sabor' : 'sabores') : '')
            .$cifra($presentaciones, $presentaciones === 1 ? 'presentación' : 'presentaciones')
            .$cifra($codigos, $codigos === 1 ? 'código' : 'códigos');

        $alertas = $avisos === [] ? '' : '<div class="space-y-1 rounded-lg bg-danger-50 px-3 py-2 text-sm text-danger-700 ring-1 ring-inset ring-danger-600/20 dark:bg-danger-400/10 dark:text-danger-400" role="alert">'
            .implode('', array_map(static fn (string $aviso): string => '<p>'.e($aviso).'</p>', $avisos))
            .'<p class="text-gray-600 dark:text-gray-400">Se puede guardar igual; revisá el precio.</p></div>';

        return new HtmlString(
            '<div class="space-y-5">'
            .$alertas
            .'<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(17rem,1fr));gap:1.25rem;align-items:start">'
            .'<div class="space-y-2.5"><div class="grid gap-2 text-center '.($conSabores ? 'grid-cols-3' : 'grid-cols-2').'">'.$cifras.'</div>'.$html.'</div>'
            .'<div class="space-y-3.5">'
            .$paso('heroicon-o-shopping-cart', 'Al vender', $alVender)
            .$paso('heroicon-o-truck', 'Al comprar', $alComprar)
            .$paso('heroicon-o-archive-box', 'En existencias', $existencias)
            .'</div></div></div>'
        );
    }

    /**
     * Una etiqueta chica: el código, «sin código»…
     */
    private static function chip(string $html, string $clases, string $titulo = ''): string
    {
        return '<span class="shrink-0 rounded-md px-1.5 py-0.5 text-xs '.$clases.'"'.($titulo !== '' ? ' title="'.e($titulo).'"' : '').'>'.$html.'</span>';
    }

    private static function precioDeTarjeta(mixed $precio): string
    {
        return is_numeric($precio) && Dinero::comparar((string) $precio, '0') > 0
            ? e(Dinero::formatear((string) $precio))
            : '<span class="text-danger-600 dark:text-danger-400">sin precio</span>';
    }

    /**
     * La línea del tipo cuando ya viene puesto (6-dic-2026): Mauricio cargaba
     * la malteada como «Combo» porque el selector estaba ahí, primero. En el
     * súper el producto nace como abarrote; el combo, el granel y lo de por
     * medida siguen a un clic.
     */
    private static function tipoVaEnLinea(Get $get, string $operation): bool
    {
        return $operation === 'create'
            && Negocio::actual()->tipoPorDefecto() !== null
            && ! (bool) $get('elegir_tipo')
            && filled($get('tipo_producto_id'))
            && ! (bool) $get('es_surtido');
    }

    private static function tipoEnLinea(Get $get): HtmlString
    {
        $tipo = $get('tipo_producto_id');
        $nombre = is_numeric($tipo) ? (string) TipoProducto::query()->whereKey((int) $tipo)->value('nombre') : '';

        return new HtmlString(
            '<p class="text-sm text-gray-600 dark:text-gray-400">Tipo: <strong class="text-gray-950 dark:text-white">'.e($nombre).'</strong>. '
            .'<button type="button" class="font-semibold text-primary-600 hover:underline dark:text-primary-400" '
            .'x-on:click="$wire.set(\'data.elegir_tipo\', true)">¿Es un combo de productos distintos, granel o por medida?</button></p>'
        );
    }

    /**
     * La caja surtida de 24 con tres sabores: 8 · 8 · 8 (6-dic-2026). Se
     * reparte al decir cuántas trae y al cambiar los sabores; después se
     * corrige a mano o al recibirla.
     */
    private static function repartirCajaSurtida(Get $get, Set $set): void
    {
        $total = $get('surtida_total');

        if (! (bool) $get('surtida_activa') || ! is_numeric($total)) {
            return;
        }

        $set('surtida_trae', app(SurtidoService::class)->repartir((string) $total, self::ordenDeSabores((array) ($get('matriz') ?? []))));
    }

    /**
     * Al encender la caja surtida: trae lo que la caja más grande del primer
     * sabor, repartido parejo, y cuesta lo que esa caja. Todo se cambia.
     */
    private static function prepararCajaSurtida(Get $get, Set $set): void
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);
        $caja = null;

        foreach (self::filasDePrecios($matriz) as $clave) {
            $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];

            if (filled($fila['base'] ?? null) && is_numeric($fila['factor_base'] ?? null)
                && ($caja === null || Dinero::comparar((string) $fila['factor_base'], (string) $caja['factor_base'], Cantidad::ESCALA) > 0)) {
                $caja = $fila;
            }
        }

        if (blank($get('surtida_total')) && $caja !== null) {
            $set('surtida_total', Cantidad::formatear((string) $caja['factor_base']));
        }

        if (blank($get('surtida_precio')) && $caja !== null && is_numeric($caja['precio_venta'] ?? null)) {
            $set('surtida_precio', Dinero::redondear((string) $caja['precio_venta']));
        }

        $trae = array_filter((array) ($get('surtida_trae') ?? []), static fn (mixed $c): bool => is_numeric($c) && Dinero::comparar((string) $c, '0', Cantidad::ESCALA) > 0);

        if ($trae === []) {
            self::repartirCajaSurtida($get, $set);
        }
    }

    private static function seccionProducto(): Section
    {
        return Section::make(match (true) {
            self::formularioSimple()             => 'El producto',
            Negocio::actual()->usa('inventario') => '1 · El producto',
            default                              => 'Producto',
        })
            ->icon('heroicon-o-cube')
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                TextInput::make('nombre')
                    ->label('Nombre')
                    ->required()
                    ->maxLength(255)
                    // Lo que no trae código se encuentra por nombre: no se
                    // repite, ni con otras tildes (14-dic-2026).
                    ->rule(static fn (?Producto $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $problema = is_string($value) ? NombreDeProducto::problema($value, $record?->getKey() !== null ? (int) $record->getKey() : null) : null;

                        if ($problema !== null) {
                            $fail($problema);
                        }
                    })
                    ->autofocus()
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Set $set, ?string $state, string $operation): void {
                        // El slug es la URL pública del catálogo: si cambia
                        // después de compartirlo, el enlace muere.
                        if ($operation === 'create' && filled($state)) {
                            $set('slug', Str::slug($state));
                        }
                    })
                    ->placeholder(fn (): string => Negocio::actual()->texto('ejemplo_producto'))
                    ->extraInputAttributes(['class' => 'text-lg font-semibold'])
                    // 6-dic-2026: se ve en mayúsculas mientras se escribe.
                    ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
                    ->columnSpanFull(),

                Select::make('tipo_producto_id')
                    ->label('Tipo de producto')
                    ->relationship('tipoProducto', 'nombre')
                    ->required()
                    ->preload()
                    ->searchable()
                    ->native(false)
                    ->live()
                    // Al elegir el tipo la matriz ya muestra la primera
                    // presentación marcada: un artículo simple queda listo para
                    // ponerle precio sin tocar nada más.
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        $set('es_surtido', TipoProducto::esSurtido($state));
                        $set('componentes', []);
                        // Sin la llave del atributo, el campo de sabores no
                        // tiene dónde escribir: Livewire no la encuentra.
                        $set('libres', self::saboresIniciales($state));
                        $set('valores', self::valoresIniciales($state));
                        $set('matriz', []);

                        if (! self::formularioSimple()) {
                            self::recalcularMatriz($get, $set);

                            return;
                        }

                        // La unidad se vende; «se compra» nace apagado en todas.
                        $set('marcas', self::marcasIniciales($state));
                        $set('con_sabores', 'uno');
                        $set('sabores_on', false);
                        $set('mas_presentaciones', false);
                        $set('unidad_id', self::unidadDelTipo($state));
                        self::recalcularMatriz($get, $set);
                        self::marcarFilas($get, $set);
                        self::recalcularTodo($get, $set);
                    })
                    // Cambiar el tipo después de tener variantes las dejaría
                    // apuntando a atributos de otro tipo (§10.3).
                    ->disabledOn('edit')
                    // En el súper ya viene puesto y va en una línea, abajo.
                    // Escondido igual se guarda: es la columna del producto.
                    ->visible(fn (Get $get, string $operation): bool => ! self::formularioSimple() && ! self::tipoVaEnLinea($get, $operation))
                    ->dehydratedWhenHidden()
                    ->hintIcon(fn (string $operation): string => $operation === 'edit' ? 'heroicon-o-lock-closed' : 'heroicon-o-information-circle')
                    ->hintIconTooltip(fn (string $operation): string => $operation === 'edit'
                        ? 'No se puede cambiar: las presentaciones ya creadas dependen de este tipo.'
                        : Negocio::actual()->texto('ejemplo_tipos')),

                Select::make('categoria_id')
                    ->label('Categoría')
                    ->relationship(
                        'categoria',
                        'nombre',
                        fn ($query) => $query->with('parent:id,nombre')->orderBy('parent_id')->orderBy('orden'),
                    )
                    // «Granos básicos › Frijoles»: con solo «Frijoles» no se
                    // sabe de qué rama es, y hay ramas que repiten nombres.
                    ->getOptionLabelFromRecordUsing(fn (Categoria $categoria): string => $categoria->parent instanceof Categoria
                        ? $categoria->parent->nombre.' › '.$categoria->nombre
                        : $categoria->nombre)
                    ->required()
                    ->preload()
                    ->searchable(),

                Select::make('marca_id')
                    ->label('Marca')
                    ->relationship('marca', 'nombre')
                    ->preload()
                    ->searchable()
                    ->placeholder('Sin marca')
                    // Crear la marca sin salir del producto: llega un producto
                    // nuevo de una marca nueva y no hay que dejar todo a medias.
                    ->createOptionForm([
                        TextInput::make('nombre')->label('Nombre de la marca')->required()->maxLength(255)->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true),
                    ])
                    ->createOptionUsing(fn (array $data): int => self::crearMarca((string) $data['nombre']))
                    ->createOptionAction(fn (Action $action): Action => $action
                        ->modalHeading('Nueva marca')
                        ->visible(fn (): bool => Auth::user()?->can('create', Marca::class) === true))
                    ->visible(fn (): bool => Negocio::actual()->usa('marcas')),

                Select::make('unidad_id')
                    ->label('Se vende por')
                    ->relationship('unidad', 'nombre')
                    ->required()
                    ->preload()
                    ->native(false)
                    ->default(fn (): ?int => Unidad::query()->where('nombre', 'Unidad')->value('id'))
                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Libra o kilo dejan vender con decimales: 1.5 lb.')
                    // En el súper la pone el tipo: unidad o libra.
                    ->hidden(fn (): bool => self::formularioSimple())
                    ->dehydratedWhenHidden(),

                ...(self::formularioSimple() ? self::isvDelProducto() : [self::campoDescripcion()]),

                // Lo pone el tipo (6-dic-2026). No es columna de productos.
                Hidden::make('es_surtido')
                    ->default(false)
                    ->dehydrated(false),

                Text::make(fn (Get $get): HtmlString => self::tipoEnLinea($get))
                    ->visible(fn (Get $get, string $operation): bool => ! self::formularioSimple() && self::tipoVaEnLinea($get, $operation))
                    ->columnSpanFull(),
                // «¿Es un combo…?» lo enciende: aparece el selector del tipo.
                Hidden::make('elegir_tipo')
                    ->default(false)
                    ->dehydrated(false),
            ]);
    }

    /**
     * La columna de la derecha: si se vende, si se publica y con qué enlace.
     * Lo que antes eran dos pestañas con un interruptor cada una.
     */
    private static function seccionVenta(): Section
    {
        $catalogo = Negocio::actual()->texto('catalogo');

        return Section::make('Venta y vitrina')
            ->icon('heroicon-o-globe-alt')
            ->schema([
                Toggle::make('activo')
                    ->label('Se puede vender')
                    ->default(true)
                    ->onColor('success')
                    ->helperText('Apagado no sale en caja ni catálogo.'),
                /*
                 * Del producto entero (5-dic-2026): la existencia vive en la
                 * principal, y la arroba y el quintal descuentan de ella. Va
                 * con los otros interruptores, no en la tabla.
                 */
                Toggle::make('controla_existencia_general')
                    ->label('Lleva inventario')
                    ->onColor('success')
                    ->default(fn (): bool => Negocio::actual()->controlaExistenciaPorDefecto())
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        foreach (array_keys((array) ($get('matriz') ?? [])) as $clave) {
                            $set("matriz.{$clave}.controla_existencia", (bool) $state);
                        }
                    })
                    ->helperText('Descuenta el stock al vender.')
                    // La caja surtida no tiene existencia: sale de lo que trae.
                    ->visible(fn (Get $get): bool => Negocio::actual()->usa('inventario') && ! (bool) $get('es_surtido')),
                Toggle::make('publicar_en_catalogo')
                    ->label("Publicar en el {$catalogo} digital")
                    ->onColor('success')
                    // D7: el valor inicial lo decide la tienda, a la vista.
                    ->default(fn (): bool => (bool) Tienda::query()->value('catalogo_publicar_por_defecto'))
                    ->live(),
                TextInput::make('orden_menu')
                    ->label("Orden en el {$catalogo}")
                    ->numeric()
                    ->default(0)
                    ->minValue(0)
                    ->helperText('Menor, más arriba.')
                    ->visible(fn (Get $get): bool => (bool) $get('publicar_en_catalogo')),
                /*
                 * Lotes con vencimiento (4-dic-2026): leche, embutidos,
                 * medicinas. La entrada pide la fecha y la venta saca primero
                 * lo que vence antes.
                 */
                Toggle::make('controla_vencimiento')
                    ->label('Controla vencimiento')
                    ->onColor('warning')
                    ->helperText('Pide la fecha al recibir; avisa 30 días antes.')
                    ->visible(fn (): bool => Negocio::actual()->usa('inventario')),
                TextInput::make('slug')
                    ->label('Enlace en el catálogo')
                    ->prefix('/')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Se llena solo con el nombre. Cambiarlo rompe los enlaces ya compartidos.'),
            ]);
    }

    private static function seccionFotos(): Section
    {
        return Section::make('Fotos')
            ->icon('heroicon-o-camera')
            ->schema(self::camposDeFotos());
    }

    private static function campoDescripcion(): Textarea
    {
        return Textarea::make('descripcion')
            ->label('Descripción')
            ->rows(2)
            ->autosize()
            ->maxLength(1000)
            ->hintIcon('heroicon-o-information-circle', tooltip: 'Opcional. Sale en el catálogo público.')
            ->placeholder(fn (): string => Negocio::actual()->texto('ejemplo_descripcion'))
            ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
            ->columnSpanFull();
    }

    /**
     * El ISV del producto, al lado de la categoría (14-dic-2026). El costo
     * va en la tabla, en la presentación que se compra.
     *
     * @return list<Component>
     */
    private static function isvDelProducto(): array
    {
        return [
            ToggleButtons::make('tasa_isv_general')
                ->label('ISV')
                ->options(self::OPCIONES_ISV)
                ->grouped()
                ->default(fn (): string => self::tasaGeneral())
                // El combo toma el de lo que trae; solo se elige si mezcla.
                ->disabled(fn (Get $get): bool => (bool) $get('es_surtido') && self::tasaDeLoQueTrae((array) ($get('componentes') ?? [])) !== null)
                ->dehydrated(false)
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                    foreach (array_keys((array) ($get('matriz') ?? [])) as $clave) {
                        $set("matriz.{$clave}.tasa_isv", $state);
                    }

                    self::recalcularTodo($get, $set);
                })
                ->helperText(fn (Get $get): string => (bool) $get('es_surtido')
                    ? 'El del combo sale de lo que trae. El precio ya lo incluye.'
                    : 'Uno para todo el producto. La canasta básica va exenta.')
                ->visible(fn (Get $get): bool => filled($get('tipo_producto_id'))),
        ];
    }

    /** Unidad o libra, según el tipo: lo que dice Negocio::altaRapida(). */
    private static function unidadDelTipo(mixed $tipoProductoId): ?int
    {
        $slug = is_numeric($tipoProductoId) ? TipoProducto::query()->whereKey((int) $tipoProductoId)->value('slug') : null;
        $forma = array_search($slug, Negocio::actual()->altaRapida(), true);
        $id = Unidad::query()->where('nombre', is_string($forma) ? $forma : 'Unidad')->value('id')
            ?? Unidad::query()->where('nombre', 'Unidad')->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @return list<Component>
     */
    private static function camposDeFotos(): array
    {
        return [
            FileUpload::make('fotos')
                ->hiddenLabel()
                ->image()
                ->multiple()
                ->reorderable()
                ->imageEditor()
                ->panelLayout('grid')
                ->directory('productos')
                ->maxSize(4096)
                ->maxFiles(6)
                // dehydrated(false): `fotos` no es columna de productos.
                // Las persiste GuardarImagenesService desde la Page, en la
                // tabla `imagenes`.
                ->dehydrated(false)
                /*
                     * §9.G.7: la clienta abre el catálogo con datos móviles. Se
                     * reduce a 1200 px de ancho ANTES de subir y se guarda en
                     * WebP, que pesa 25-35% menos sin pérdida visible.
                     */
                ->imageResizeMode('contain')
                ->imageResizeTargetWidth('1200')
                ->imageResizeUpscale(false)
                ->saveUploadedFileUsing(
                    // maxWidth en el servidor: el resize del navegador es
                    // una optimización, no una garantía. Esta línea sí.
                    fn (TemporaryUploadedFile $file): string => ImageOptimizer::toWebp(
                        file: $file,
                        directory: 'productos',
                        quality: 82,
                        maxWidth: 1200,
                    )
                )
                ->helperText('Hasta 6. La primera es la portada.'),
        ];
    }

    /**
     * CAJA SURTIDA (6-dic-2026): "una caja trae un código de barras y esa
     * caja trae 3 presentaciones, cada una con su código: vainilla, chocolate
     * y fresa". La caja tiene su código y su precio; acá se dice qué trae.
     * Cada sabor es su producto, con su existencia: venderla descuenta de
     * cada uno, y al recibirla la entrada la abre para corregir el reparto.
     */
    private static function seccionSurtido(): Section
    {
        return Section::make('Qué trae')
            ->icon('heroicon-o-squares-plus')
            ->description('Para combos y canastas de productos DISTINTOS. ¿Son sabores de un mismo producto (malteada de vainilla, chocolate y fresa)? Cargalos en un solo producto con «Viene en sabores u olores»: ahí va la caja surtida. Si cada uno trae su tamaño (ml o g), el costo del combo se reparte por tamaño al recibirlo.')
            ->columnSpanFull()
            ->visible(fn (Get $get): bool => (bool) $get('es_surtido'))
            ->schema([
                Repeater::make('componentes')
                    ->hiddenLabel()
                    ->dehydrated(false)
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->required(fn (Get $get): bool => (bool) $get('es_surtido'))
                    ->validationMessages(['required' => 'Decí qué trae la caja: al menos un producto.'])
                    ->addActionLabel('Agregar lo que trae')
                    ->table([
                        TableColumn::make('Producto')->width('45%')->alignment(Alignment::Start)->markAsRequired(),
                        TableColumn::make('Cuántas trae')->width('15%')->alignment(Alignment::End)->markAsRequired(),
                        TableColumn::make('Tamaño (ml o g)')->width('18%')->alignment(Alignment::End),
                        TableColumn::make('Costo')->width('22%')->alignment(Alignment::End),
                    ])
                    ->schema([
                        Select::make('componente_id')
                            ->hiddenLabel()
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => app(SurtidoService::class)->opciones($search))
                            ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value)
                                ? (app(SurtidoService::class)->etiquetas([(int) $value])[(int) $value] ?? null)
                                : null)
                            ->searchPrompt('Escaneá o escribí el producto')
                            ->noSearchResultsMessage('Solo productos sueltos que llevan inventario.')
                            ->placeholder('Elegí el producto')
                            ->required()
                            ->distinct()
                            ->validationMessages(['distinct' => 'Ese producto ya está en la caja: sumá la cantidad en su fila.'])
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                self::recalcularCostoDeSurtida($get, $set, '../../');
                            }),
                        TextInput::make('cantidad')
                            ->hiddenLabel()
                            ->numeric()
                            ->minValue(0.001)
                            ->required()
                            ->placeholder('Ej. 8')
                            ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                self::recalcularCostoDeSurtida($get, $set, '../../');
                            }),
                        // 14-dic-2026: "que calcule cuánto sale cada ml". Con
                        // el de todos, la entrada reparte el costo por tamaño.
                        TextInput::make('medida')
                            ->hiddenLabel()
                            ->numeric()
                            ->minValue(0.001)
                            ->placeholder('Ej. 700')
                            ->extraInputAttributes(['class' => 'text-right tabular-nums']),
                        Text::make(fn (Get $get): HtmlString => self::costoDeComponente($get)),
                    ])
                    ->live()
                    // Al quitar una fila también cambia el costo de la caja.
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        self::recalcularCostoDeSurtida($get, $set, '');
                    }),

                Text::make(fn (Get $get): HtmlString => self::resumenDeSurtida($get)),
            ]);
    }

    /**
     * El costo de la caja es lo que trae, a costo de hoy. Pasa a la fila de
     * precio, y con ganancia % el precio se calcula solo.
     *
     * `$raiz` es dónde están `componentes` y `matriz` vistos desde quien
     * llama: '' desde arriba, '../../' desde una celda.
     */
    private static function recalcularCostoDeSurtida(Get $get, Set $set, string $raiz): void
    {
        $costo = self::costoLegible(app(SurtidoService::class)->costoDe((array) ($get($raiz.'componentes') ?? [])));

        // El ISV del combo es el de lo que trae (14-dic-2026): no se elige.
        $tasa = self::tasaDeLoQueTrae((array) ($get($raiz.'componentes') ?? []));

        if ($tasa !== null) {
            $set("{$raiz}tasa_isv_general", $tasa);
        }

        foreach (array_keys((array) ($get($raiz.'matriz') ?? [])) as $clave) {
            $set("{$raiz}matriz.{$clave}.costo", $costo);
            $set("{$raiz}matriz.{$clave}.costo_fijo", true);

            if ($tasa !== null) {
                $set("{$raiz}matriz.{$clave}.tasa_isv", $tasa);
            }
        }

        self::recalcularPrecios($get, $set, $raiz);
    }

    /**
     * La tasa de lo que trae el combo, si todo paga la misma. Null si no trae
     * nada o mezcla exento con gravado.
     *
     * @param array<int|string, mixed> $filas
     */
    private static function tasaDeLoQueTrae(array $filas): ?string
    {
        $tasas = Variante::query()->whereIn('id', self::idsDeLoQueTrae($filas))->pluck('tasa_isv')
            ->map(static fn (mixed $t): string => number_format((float) $t, 4, '.', ''))
            ->unique()
            ->values();

        return $tasas->count() === 1 ? (string) $tasas->first() : null;
    }

    /**
     * @param array<int|string, mixed> $filas
     *
     * @return list<int>
     */
    private static function idsDeLoQueTrae(array $filas): array
    {
        $ids = [];

        foreach ($filas as $fila) {
            if (is_array($fila) && is_numeric($fila['componente_id'] ?? null)) {
                $ids[] = (int) $fila['componente_id'];
            }
        }

        return $ids;
    }

    /**
     * «L 40.00» y debajo «L 5.00 c/u»: lo que pone ese producto en la caja.
     */
    private static function costoDeComponente(Get $get): HtmlString
    {
        $id = $get('componente_id');

        if (! is_numeric($id)) {
            return new HtmlString('<span class="block text-end text-gray-400">—</span>');
        }

        $unitario = CostoConIsv::paraMostrar(
            app(SurtidoService::class)->costosVigentes([(int) $id])[(int) $id] ?? '0',
            Variante::query()->whereKey((int) $id)->value('tasa_isv') ?? '0',
        );
        $cantidad = is_numeric($get('cantidad')) ? (string) $get('cantidad') : '0';

        return new HtmlString(
            '<span class="block text-end leading-tight">'
            .'<span class="block text-sm font-semibold tabular-nums text-gray-950 dark:text-white">'.e(Dinero::formatear(Dinero::multiplicar($unitario, $cantidad))).'</span>'
            .'<span class="block text-xs tabular-nums text-gray-500 dark:text-gray-400">'.e(Dinero::formatearCosto($unitario)).' c/u</span>'
            .'</span>'
        );
    }

    /**
     * «Trae 24 en total · le cuesta L 120.00».
     */
    private static function resumenDeSurtida(Get $get): HtmlString
    {
        $servicio = app(SurtidoService::class);
        $filas = (array) ($get('componentes') ?? []);
        $total = '0';

        foreach ($filas as $fila) {
            if (is_array($fila) && is_numeric($fila['componente_id'] ?? null) && is_numeric($fila['cantidad'] ?? null)) {
                $total = Dinero::sumar($total, (string) $fila['cantidad']);
            }
        }

        if (Dinero::esCero($total)) {
            return new HtmlString('<span class="text-sm text-gray-500 dark:text-gray-400">Agregá cada sabor con cuántas trae. Se puede escanear su código.</span>');
        }

        // Lo que suman sueltos y el ISV, que sale de lo que trae (14-dic-2026).
        $precios = Variante::query()->whereIn('id', self::idsDeLoQueTrae($filas))->pluck('precio_venta', 'id');
        $sueltos = '0';

        foreach ($filas as $fila) {
            if (is_array($fila) && is_numeric($fila['componente_id'] ?? null) && is_numeric($fila['cantidad'] ?? null)) {
                $sueltos = Dinero::sumar($sueltos, Dinero::multiplicar((string) ($precios[(int) $fila['componente_id']] ?? '0'), (string) $fila['cantidad']));
            }
        }

        $tasa = self::tasaDeLoQueTrae($filas);
        $isv = $tasa === null
            ? '<span class="block text-warning-600 dark:text-warning-400">Trae productos con ISV distinto (exento y gravado): el combo se cobra con el ISV que elijas arriba.</span>'
            : '<span class="block text-gray-500 dark:text-gray-400">ISV: '.(Dinero::comparar($tasa, '0') > 0 ? e(rtrim(rtrim(Dinero::redondear(Dinero::multiplicar($tasa, '100')), '0'), '.')).' %' : 'exento').', el de lo que trae. El precio ya lo incluye: no se suma otra vez.</span>';

        return new HtmlString(
            '<span class="text-sm text-gray-700 dark:text-gray-300">Trae <strong class="tabular-nums">'.e(Cantidad::formatear($total)).'</strong> en total'
            .' · le cuesta <strong class="tabular-nums">'.e(Dinero::formatear($servicio->costoDe($filas))).'</strong>'
            .(Dinero::comparar($sueltos, '0') > 0 ? ' · sueltos se venden a <strong class="tabular-nums">'.e(Dinero::formatear($sueltos)).'</strong>' : '')
            .$isv.'</span>'
        );
    }

    /**
     * 5-dic-2026: "el costo es el mismo para todos, se calcula en automático
     * ya que se vende por libra; lo que cambia es el margen de cada
     * presentación". Arriba de la tabla va lo que es del PRODUCTO (la ganancia
     * general y el ISV); en cada fila, lo de esa presentación: su costo (la
     * libra × lo que trae, sin escribirlo), su ganancia si es otra, y el
     * precio con el sugerido debajo para aceptarlo con un clic.
     */
    private static function seccionPresentaciones(): Section
    {
        return Section::make(fn (): string => Negocio::actual()->usa('inventario') ? 'Presentaciones y precios' : 'Variantes y precios')
            ->description(fn (Get $get): string => match (true) {
                blank($get('tipo_producto_id'))      => 'Aparecen al elegir el tipo de producto.',
                (bool) $get('es_surtido')            => 'El costo es lo que trae la caja. Con ganancia %, el precio se calcula solo.',
                Negocio::actual()->usa('inventario') => 'El costo sale de la principal. Con ganancia %, el precio se calcula solo.',
                default                              => 'Marcá lo que vendés y ponele precio a cada fila (con ISV).',
            })
            ->icon('heroicon-o-table-cells')
            ->key('presentaciones')
            ->columnSpanFull()
            ->schema([
                Text::make('Primero elegí el tipo de producto, arriba.')
                    ->color('gray')
                    ->visible(fn (Get $get): bool => blank($get('tipo_producto_id'))),

                Grid::make(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema(fn (Get $get): array => self::checkboxesDeAtributos($get('tipo_producto_id')))
                    ->key('checkboxes-atributos'),

                /*
                 * Lo que es del PRODUCTO, en un renglón de tres: el código, la
                 * ganancia general y el ISV. Las explicaciones van en el ícono
                 * de información para que los tres campos queden parejos.
                 */
                Grid::make(['default' => 1, 'md' => 3])
                    ->visible(fn (Get $get): bool => filled($get('tipo_producto_id')))
                    ->schema([
                        /*
                         * 5-dic-2026: "el código de barras solo se registra
                         * una vez en el producto, no es necesario que se
                         * muestre en cada línea de presentación". Es el de la
                         * principal; la arroba y el quintal lo comparten, y
                         * al escanearlo la caja pregunta cuál.
                         */
                        TextInput::make('codigo_producto')
                            ->label(fn (Get $get): string => (bool) $get('es_surtido') ? 'Código de la caja' : 'Código de barras')
                            ->maxLength(64)
                            ->placeholder('Escaneá el código')
                            ->dehydrated(false)
                            ->prefixIcon('heroicon-o-qr-code')
                            ->hintIcon('heroicon-o-information-circle')
                            ->hintIconTooltip(fn (Get $get): string => (bool) $get('es_surtido')
                                ? 'El que trae la caja por fuera. Cada sabor de adentro tiene el suyo, en su producto.'
                                : 'El de la unidad. Una presentación con su propio código (la caja de un sabor) lo lleva en su fila; las que no, al escanear este la caja pregunta cuál.')
                            ->extraInputAttributes(['x-on:keydown.enter.prevent' => '', 'class' => 'font-mono'])
                            ->rule(fn (Get $get, ?Producto $record): Closure => self::reglaDeCodigoDelProducto($get, $record))
                            // Con sabores, cada uno trae su código: va en su fila (6-dic-2026).
                            ->visible(fn (Get $get): bool => Negocio::actual()->usa('inventario') && ! self::conSabores((array) ($get('matriz') ?? []))),
                        TextInput::make('ganancia')
                            ->label('Ganancia general')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(1000)
                            ->suffix('% sobre el costo')
                            ->placeholder('Ej. 20')
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'Con ganancia, el precio se calcula solo. Vale para todas las presentaciones, salvo la que tenga la suya.')
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                self::recalcularPrecios($get, $set, '');
                            })
                            ->visible(fn (): bool => Negocio::actual()->usa('inventario')),
                        Select::make('tasa_isv_general')
                            ->label('ISV')
                            ->options(self::OPCIONES_ISV)
                            ->selectablePlaceholder(false)
                            ->native(false)
                            ->default(fn (): string => self::tasaGeneral())
                            ->dehydrated(false)
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'Uno para todo el producto. La canasta básica va Exento.')
                            ->live()
                            // Una tasa para todo el producto: la libra y el
                            // quintal de frijol no pagan distinto ISV.
                            ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                foreach (array_keys((array) ($get('matriz') ?? [])) as $clave) {
                                    $set("matriz.{$clave}.tasa_isv", $state);
                                }

                                self::recalcularPrecios($get, $set, '');
                            }),
                    ]),

                Repeater::make('matriz')
                    ->hiddenLabel()
                    ->dehydrated(false)
                    ->addable(false)
                    ->reorderable(false)
                    ->deletable()
                    ->deleteAction(fn ($action) => $action->requiresConfirmation()
                        ->modalHeading('Descartar esta presentación')
                        ->modalDescription('Se desactiva, no se borra: si ya tuvo ventas, el histórico tiene que seguir cuadrando.'))
                    ->table(fn (): array => self::columnasDeMatriz())
                    ->schema(fn (): array => self::camposDeMatriz())
                    // Los ajustes finos de la tabla viven en el tema
                    // (resources/css/filament/admin/theme.css).
                    ->extraAttributes(['class' => 'olympo-matriz'])
                    ->visible(fn (Get $get): bool => filled($get('tipo_producto_id'))),

            ]);
    }

    /** @var array<string, string> */
    private const OPCIONES_ISV = [
        '0.1500' => '15 %',
        '0.1800' => '18 %',
        '0.0000' => 'Exento',
    ];

    private static function tasaGeneral(): string
    {
        return number_format((float) config('honduras.impuestos.isv.tasa_general'), 4, '.', '');
    }

    /**
     * Las columnas de la matriz, en el orden en que se piensa una
     * presentación (5-dic-2026): qué es, con qué código, de qué es empaque y
     * cuántas trae; cuánto cuesta, cuánto se le gana y a cuánto se vende.
     *
     * Las de presentaciones solo salen si el negocio lleva inventario: en la
     * cafetería eran columnas vacías que achicaban el precio (13-oct-2026).
     * El ISV y el inventario subieron arriba de la tabla: son del producto, y
     * la tabla tiene que caber en la laptop del mostrador sin cortar el
     * código ni el precio.
     * El SKU no se muestra: lo genera el sistema y nadie lo escribe; sigue
     * viajando en la fila y se guarda igual.
     *
     * @return list<TableColumn>
     */
    private static function columnasDeMatriz(): array
    {
        $inventario = Negocio::actual()->usa('inventario');

        /*
         * Anchos en PORCENTAJE (5-dic-2026): con anchos fijos, en una pantalla
         * grande la columna sin ancho se tragaba todo lo que sobraba y la
         * tabla quedaba con media pantalla vacía al lado de «Libra». Así cada
         * columna crece en proporción. Los números van a la derecha, como se
         * leen; el texto a la izquierda.
         */
        if ($inventario) {
            return [
                TableColumn::make(Negocio::actual()->texto('columna_variante'))->width('13%')->alignment(Alignment::Start),
                // 6-dic-2026: el código de cada sabor y de la caja de un sabor.
                // Ancho para que se lea completo: 13 dígitos.
                TableColumn::make('Código de barras')->width('17%')->alignment(Alignment::Start),
                TableColumn::make('Es empaque de')->width('10%')->alignment(Alignment::Start),
                TableColumn::make('Cuántas trae')->width('8%')->alignment(Alignment::End),
                TableColumn::make('Costo')->width('9%')->alignment(Alignment::End),
                TableColumn::make('Ganancia %')->width('8%')->alignment(Alignment::End),
                TableColumn::make('Sugerido')->width('10%')->alignment(Alignment::End),
                TableColumn::make('Precio venta')->width('11%')->alignment(Alignment::End)->markAsRequired(),
                TableColumn::make('Activa')->width('6%')->alignment(Alignment::Center),
            ];
        }

        return [
            TableColumn::make(Negocio::actual()->texto('columna_variante'))->alignment(Alignment::Start),
            TableColumn::make('Código de barras')->width('10rem')->alignment(Alignment::Start),
            TableColumn::make('Costo')->width('7rem')->alignment(Alignment::End),
            TableColumn::make('Precio venta')->width('8rem')->alignment(Alignment::End)->markAsRequired(),
            TableColumn::make('Activa')->width('4.5rem')->alignment(Alignment::Center),
        ];
    }

    /**
     * Los campos, en el MISMO orden que columnasDeMatriz().
     *
     * Lo que no se muestra igual viaja en el estado de la fila (lo arman
     * recalcularMatriz / matrizDesde): esconder una columna no apaga el
     * control de existencia de nadie. El ISV y el inventario se ponen arriba
     * para todo el producto.
     *
     * @return list<Component>
     */
    private static function camposDeMatriz(): array
    {
        $inventario = Negocio::actual()->usa('inventario');

        $campos = [
            Text::make(fn (Get $get): HtmlString => self::nombreEnCelda($get)),
        ];

        /*
         * Sin inventario (la cafetería) cada variante puede llevar su código.
         * El lector termina con Enter, y un Enter en un formulario lo guarda:
         * se intercepta para que escanear llene la celda y nada más (§9.F5).
         */
        if (! $inventario) {
            $campos[] = TextInput::make('codigo')
                ->maxLength(64)
                ->placeholder('Escaneá')
                ->extraInputAttributes(['x-on:keydown.enter.prevent' => '', 'class' => 'font-mono text-sm'])
                ->rule(fn (Get $get): Closure => self::reglaDeCodigo($get));
        }

        /*
         * 6-dic-2026: "a veces la caja trae de una sola presentación, una caja
         * solo de vainilla, con su código". El empaque puede llevar el código
         * que trae por fuera: escanearlo mete la caja directo. Vacío = usa el
         * del producto y la caja pregunta cuál. La principal usa el de arriba.
         */
        if ($inventario) {
            $campos[] = Group::make([
                TextInput::make('codigo')
                    ->hiddenLabel()
                    ->maxLength(64)
                    // Con sabores, la unidad de cada uno trae SU código; la
                    // caja de un sabor, el suyo o el de su sabor.
                    ->placeholder(fn (Get $get): string => self::esLaPrincipal($get) ? 'Escaneá' : 'Opcional')
                    ->extraInputAttributes(['x-on:keydown.enter.prevent' => '', 'class' => 'font-mono text-sm'])
                    ->rule(fn (Get $get): Closure => self::reglaDeCodigoDeEmpaque($get))
                    ->visible(fn (Get $get): bool => ! self::esLaPrincipal($get) || self::conSabores((array) ($get('../../matriz') ?? []))),
                Text::make('—')
                    ->color('gray')
                    ->visible(fn (Get $get): bool => self::esLaPrincipal($get) && ! self::conSabores((array) ($get('../../matriz') ?? []))),
            ]);
        }

        /*
         * La principal no es empaque de nada: en vez de un «No» y un «1»
         * apagados, una raya. Los empaques muestran de qué son y cuántas
         * traen (5-dic-2026).
         */
        if ($inventario) {
            $campos[] = Group::make([
                Select::make('base')
                    ->hiddenLabel()
                    ->options(fn (Get $get): array => self::opcionesDeBase($get))
                    ->placeholder('No')
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set): void {
                        self::recalcularCostos($get, $set, '../../');
                    })
                    ->visible(fn (Get $get): bool => ! self::esLaPrincipal($get)),
                Text::make('—')
                    ->color('gray')
                    ->visible(fn (Get $get): bool => self::esLaPrincipal($get)),
            ]);
            $campos[] = Group::make([
                TextInput::make('factor_base')
                    ->hiddenLabel()
                    ->numeric()
                    ->minValue(0.001)
                    ->default('1')
                    ->placeholder('¿?')
                    ->required(fn (Get $get): bool => filled($get('base')))
                    ->validationMessages(['required' => '¿Cuántas trae?'])
                    ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                    ->disabled(fn (Get $get): bool => blank($get('base')))
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $old, mixed $state): void {
                        // La caja de 24 de Vainilla: la de Fresa también trae 24.
                        self::copiarALosOtrosSabores($get, $set, 'factor_base', $old, $state);
                        self::recalcularCostos($get, $set, '../../');
                    })
                    ->visible(fn (Get $get): bool => ! self::esLaPrincipal($get)),
                Text::make('—')
                    ->color('gray')
                    ->extraAttributes(['class' => 'text-right'])
                    ->visible(fn (Get $get): bool => self::esLaPrincipal($get)),
            ]);
        }

        /*
         * Con inventario el costo NO se escribe en los empaques: es el de la
         * principal por lo que traen, y se muestra como texto. La principal
         * muestra el promedio del inventario; si todavía no entró nada, se
         * escribe el costo inicial.
         */
        $costoEditable = TextInput::make('costo')
            ->hiddenLabel()
            ->numeric()
            ->minValue(0)
            ->step('0.0001')
            ->placeholder('0.00')
            ->extraInputAttributes(['class' => 'text-right tabular-nums'])
            ->default('0')
            ->live(onBlur: true)
            ->afterStateUpdated(function (Get $get, Set $set, mixed $old, mixed $state) use ($inventario): void {
                if ($inventario) {
                    self::copiarALosOtrosSabores($get, $set, 'costo', $old, $state);
                    self::recalcularCostos($get, $set, '../../');
                }
            });

        if ($inventario) {
            $campos[] = Group::make([
                $costoEditable
                    ->visible(fn (Get $get): bool => blank($get('base')) && ! (bool) $get('costo_fijo'))
                    ->placeholder('Costo inicial'),
                Text::make(fn (Get $get): HtmlString => self::costoEnTexto($get))
                    ->visible(fn (Get $get): bool => filled($get('base')) || (bool) $get('costo_fijo')),
            ]);
        } else {
            $campos[] = $costoEditable;
        }

        if ($inventario) {
            $campos[] = TextInput::make('ganancia')
                ->numeric()
                ->minValue(0)
                ->maxValue(1000)
                ->placeholder(fn (Get $get): string => is_numeric($get('../../ganancia'))
                    ? self::porcentaje((string) $get('../../ganancia'))
                    : '—')
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set, mixed $old, mixed $state): void {
                    self::copiarALosOtrosSabores($get, $set, 'ganancia', $old, $state);
                    self::recalcularPrecios($get, $set, '../../');
                });
        }

        /*
         * El sugerido en su propia columna, en un renglón (5-dic-2026: "más
         * compacto"): debajo del precio cada fila crecía al doble de alto.
         * Un clic lo pasa al precio.
         */
        if ($inventario) {
            $campos[] = Text::make(fn (Get $get, Component $component): HtmlString => self::sugeridoEnCelda($get, $component));
        }

        /*
         * Texto con reglas de número, no `numeric()`: el campo numérico guarda
         * un número y el precio calculado se veía «16.5» en vez de «16.50».
         * Lempiras siempre con dos decimales.
         */
        $campos[] = TextInput::make('precio_venta')
            ->required()
            ->inputMode('decimal')
            ->rules(['numeric', 'min:0'])
            ->placeholder('0.00')
            ->extraInputAttributes(['class' => 'text-right tabular-nums font-semibold'])
            ->live(onBlur: true)
            // "Copian y se editan" (6-dic-2026): el precio de Vainilla · Unidad
            // lo toman los otros sabores en la misma presentación.
            ->afterStateUpdated(function (Get $get, Set $set, mixed $old, mixed $state): void {
                self::copiarALosOtrosSabores($get, $set, 'precio_venta', $old, $state);
            });

        $campos[] = Toggle::make('activo')
            ->hiddenLabel()
            ->default(true);

        return $campos;
    }

    /**
     * «Libra» con su etiqueta de «Principal», o «Arroba» sola.
     */
    private static function nombreEnCelda(Get $get): HtmlString
    {
        $nombre = is_string($get('nombre')) && $get('nombre') !== '' ? $get('nombre') : 'Única';

        // Con sabores (6-dic-2026): el sabor arriba y la presentación abajo,
        // sin la etiqueta: cada sabor lleva su propia existencia.
        if (is_numeric($get('variedad')) && str_contains($nombre, ' · ')) {
            return new HtmlString(
                '<span class="block font-semibold leading-tight text-gray-950 dark:text-white">'.e(Str::before($nombre, ' · ')).'</span>'
                .'<span class="block text-sm leading-tight text-gray-600 dark:text-gray-400">'.e(Str::after($nombre, ' · ')).'</span>'
            );
        }

        $etiqueta = Negocio::actual()->usa('inventario') && self::esLaPrincipal($get)
            ? ' <span class="ms-1.5 inline-flex items-center rounded-md bg-primary-50 px-1.5 py-0.5 text-xs font-medium text-primary-700 ring-1 ring-inset ring-primary-600/20 dark:bg-primary-400/10 dark:text-primary-300 dark:ring-primary-400/30">Principal</span>'
            : '';

        return new HtmlString('<span class="font-semibold text-gray-950 dark:text-white">'.e($nombre).'</span>'.$etiqueta);
    }

    /**
     * ¿Esta fila es la principal del producto? La primera que no es empaque
     * de otra. Otra fila suelta (un producto aparte en la misma matriz) sigue
     * pudiendo engancharse.
     */
    private static function esLaPrincipal(Get $get): bool
    {
        if (filled($get('base'))) {
            return false;
        }

        // Con sabores, cada sabor tiene la suya: la unidad de Vainilla, la de
        // Chocolate… (6-dic-2026). Sin sabores, la primera de todas.
        $variedad = $get('variedad');

        foreach ((array) ($get('../../matriz') ?? []) as $fila) {
            if (is_array($fila) && blank($fila['base'] ?? null) && self::idDeSabor($fila['variedad'] ?? null) === self::idDeSabor($variedad)) {
                return isset($fila['clave']) && (string) $fila['clave'] === (string) $get('clave');
            }
        }

        return false;
    }

    /**
     * El sabor de una fila como entero, o null: del estado de Livewire llega
     * como número o como texto.
     */
    private static function idDeSabor(mixed $variedad): ?int
    {
        return is_numeric($variedad) ? (int) $variedad : null;
    }

    /**
     * ¿El producto tiene sabores? (6-dic-2026). Basta con que una fila lo
     * diga: recalcularMatriz y matrizDesde lo ponen en cada una.
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function conSabores(array $matriz): bool
    {
        foreach ($matriz as $fila) {
            if (is_array($fila) && filled($fila['variedad'] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los sabores de la matriz, en el orden en que aparecen: [id => «Vainilla»].
     *
     * @param array<int|string, mixed> $matriz
     *
     * @return array<int, string>
     */
    private static function saboresDe(array $matriz): array
    {
        $ids = [];

        foreach ($matriz as $fila) {
            if (is_array($fila) && is_numeric($fila['variedad'] ?? null)) {
                $ids[(int) $fila['variedad']] = (int) $fila['variedad'];
            }
        }

        if ($ids === []) {
            return [];
        }

        $nombres = AtributoValor::query()->whereIn('id', $ids)->pluck('valor', 'id');
        $sabores = [];

        foreach ($ids as $id) {
            $sabores[$id] = (string) ($nombres[$id] ?? '');
        }

        return $sabores;
    }

    /**
     * La presentación de una fila sin su sabor: «Caja» de Vainilla y «Caja»
     * de Fresa dan la misma. Sirve para copiar precios entre sabores.
     *
     * @param array<int|string, mixed> $valores
     */
    private static function clavePresentacion(array $valores, mixed $variedad): string
    {
        $ids = array_map(intval(...), array_values(array_filter($valores, 'is_numeric')));

        if (is_numeric($variedad)) {
            $ids = array_values(array_diff($ids, [(int) $variedad]));
        }

        return Variante::construirClaveAtributos($ids);
    }

    /**
     * "Copian y se editan" (6-dic-2026): lo que se escribe en el PRIMER sabor
     * —el precio, la ganancia, cuántas trae la caja, el costo inicial— lo
     * toman los otros en la MISMA presentación si estaban vacíos o tenían lo
     * mismo de antes. El que se cambió a mano queda como lo dejaron. El
     * código nunca: cada sabor trae el suyo.
     */
    private static function copiarALosOtrosSabores(Get $get, Set $set, string $campo, mixed $anterior, mixed $nuevo): void
    {
        if (! is_numeric($nuevo) || ! is_numeric($get('variedad'))) {
            return;
        }

        // Manda el PRIMER sabor: lo que se cambia en Fresa queda en Fresa.
        $primero = array_key_first(self::saboresDe((array) ($get('../../matriz') ?? [])));

        if ($primero !== (int) $get('variedad')) {
            return;
        }

        $propia = (string) $get('clave');
        $presentacion = self::clavePresentacion((array) ($get('valores') ?? []), $get('variedad'));

        foreach ((array) ($get('../../matriz') ?? []) as $clave => $fila) {
            if (! is_array($fila) || (string) ($fila['clave'] ?? '') === $propia) {
                continue;
            }

            if (self::clavePresentacion((array) ($fila['valores'] ?? []), $fila['variedad'] ?? null) !== $presentacion) {
                continue;
            }

            // El costo con mercadería es el promedio del inventario: no se pisa.
            if ($campo === 'costo' && (bool) ($fila['costo_fijo'] ?? false)) {
                continue;
            }

            $actual = $fila[$campo] ?? null;
            $igualQueAntes = is_numeric($actual) && is_numeric($anterior) && Dinero::comparar((string) $actual, (string) $anterior, 4) === 0;
            $vacio = blank($actual) || ($campo === 'costo' && is_numeric($actual) && Dinero::esCero((string) $actual));

            if ($vacio || $igualQueAntes) {
                $set("../../matriz.{$clave}.{$campo}", $campo === 'precio_venta' ? Dinero::redondear($nuevo) : $nuevo);
            }
        }
    }

    /**
     * El sugerido de la fila: «✓ L 18.00» si el precio ya es ese, o un botón
     * con el monto que lo pasa al precio. En rojo si el precio quedó por
     * debajo: se está comiendo la ganancia.
     */
    private static function sugeridoEnCelda(Get $get, Component $component): HtmlString
    {
        $sugerido = self::sugeridoDeFila($get, '../../');

        if ($sugerido === null) {
            return new HtmlString('<span class="block text-end text-gray-400" title="Falta el costo o la ganancia">—</span>');
        }

        $precio = $get('precio_venta');
        $texto = e(Dinero::formatear($sugerido));

        if (is_numeric($precio) && Dinero::comparar($precio, $sugerido) === 0) {
            return new HtmlString('<span class="block text-end text-sm font-medium tabular-nums text-success-600 dark:text-success-400" title="El precio ya es el sugerido">✓ '.$texto.'</span>');
        }

        $debajo = is_numeric($precio) && Dinero::comparar($precio, $sugerido) < 0;
        $color = $debajo
            ? 'text-danger-600 ring-danger-600/30 hover:bg-danger-50 dark:text-danger-400 dark:hover:bg-danger-400/10'
            : 'text-gray-700 ring-gray-950/10 hover:bg-gray-50 dark:text-gray-200 dark:ring-white/15 dark:hover:bg-white/5';
        $ruta = e($component->getContainer()->getStatePath().'.precio_venta');
        $titulo = $debajo ? 'El precio está por debajo: se come la ganancia. Clic para usar el sugerido.' : 'Clic para usar este precio';

        return new HtmlString(
            '<span class="block text-end"><button type="button" title="'.e($titulo).'" '
            .'x-on:click="$wire.set(\''.$ruta.'\', \''.e($sugerido).'\')" '
            .'class="inline-flex items-center rounded-md px-2 py-1 text-sm font-semibold tabular-nums ring-1 ring-inset transition '.$color.'">'
            .$texto.'</button></span>'
        );
    }

    /**
     * El costo calculado de una fila, como texto: "L 1,300.00" y debajo de
     * dónde sale ("× 100" o "promedio").
     */
    private static function costoEnTexto(Get $get): HtmlString
    {
        $costo = is_numeric($get('costo')) ? $get('costo') : '0';
        $origen = match (true) {
            filled($get('base'))            => self::nombreDeFila($get, (string) $get('base')).' × '.Cantidad::formatear(is_numeric($get('factor_base')) ? (string) $get('factor_base') : '0'),
            (bool) $get('../../es_surtido') => 'Lo que trae la caja',
            default                         => 'Promedio del inventario',
        };

        return new HtmlString(
            '<span class="block whitespace-nowrap text-end text-sm font-semibold tabular-nums text-gray-950 dark:text-white" title="'.e($origen).'">'
            .e(Dinero::formatearCosto($costo)).'</span>'
        );
    }

    /**
     * El sugerido de una fila: su costo × (1 + su ganancia o la general) ×
     * (1 + ISV), cerrado como lo pide el negocio (al lempira en el súper).
     * Null sin costo o sin ganancia.
     */
    private static function sugeridoDeFila(Get $get, string $raiz): ?string
    {
        $costo = $get('costo');
        $ganancia = is_numeric($get('ganancia')) ? $get('ganancia') : $get($raiz.'ganancia');

        if (! is_numeric($costo) || Dinero::comparar($costo, '0') <= 0 || ! is_numeric($ganancia)) {
            return null;
        }

        $tasa = $get('tasa_isv');

        return PrecioSugeridoService::precioPara($costo, $ganancia, is_numeric($tasa) ? $tasa : self::tasaGeneral());
    }

    /**
     * 5-dic-2026, DECISIÓN de Mauricio: "el precio de venta se recalcula en
     * automático si es por porcentaje; si no, el usuario lo cambia a mano".
     * Cada fila con costo y con ganancia (la suya o la general) pasa a su
     * precio; la que no tiene ganancia se queda como la dejó la dueña. Se
     * guarda al guardar el producto.
     *
     * `$raiz` es dónde está `matriz` visto desde quien llama: '' desde
     * arriba, '../../' desde una celda.
     */
    private static function recalcularPrecios(Get $get, Set $set, string $raiz): void
    {
        $general = $get($raiz.'ganancia');

        foreach ((array) ($get($raiz.'matriz') ?? []) as $clave => $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $costo = $fila['costo'] ?? null;
            $suya = is_numeric($fila['ganancia'] ?? null) ? $fila['ganancia'] : $general;

            if (! is_numeric($costo) || Dinero::comparar($costo, '0') <= 0 || ! is_numeric($suya)) {
                continue;
            }

            $tasa = is_numeric($fila['tasa_isv'] ?? null) ? $fila['tasa_isv'] : self::tasaGeneral();
            $set("{$raiz}matriz.{$clave}.precio_venta", PrecioSugeridoService::precioPara($costo, $suya, $tasa));
        }
    }

    /**
     * El costo de los empaques sale de su principal: la arroba es la libra ×
     * 25. Se recalcula cuando cambia el costo de la principal, el empaque al
     * que pertenece o cuántas trae.
     *
     * `$raiz` es dónde está `matriz` visto desde quien llama: '' desde
     * arriba, '../../' desde una celda.
     */
    private static function recalcularCostos(Get $get, Set $set, string $raiz): void
    {
        /** @var array<int|string, mixed> $filas */
        $filas = $get($raiz.'matriz') ?? [];

        foreach (self::costosDeEmpaques($filas) as $clave => $costo) {
            $set("{$raiz}matriz.{$clave}.costo", $costo);
        }

        // Cambió el costo: lo que va por ganancia % sigue a su costo.
        self::recalcularPrecios($get, $set, $raiz);
    }

    /**
     * @param array<int|string, mixed> $filas
     *
     * @return array<int|string, string> costo por clave de fila, solo empaques
     */
    private static function costosDeEmpaques(array $filas): array
    {
        $costoPorClave = [];

        foreach ($filas as $fila) {
            if (is_array($fila) && isset($fila['clave'])) {
                $costoPorClave[(string) $fila['clave']] = is_numeric($fila['costo'] ?? null) ? (string) $fila['costo'] : '0';
            }
        }

        $salida = [];

        foreach ($filas as $indice => $fila) {
            if (! is_array($fila) || blank($fila['base'] ?? null)) {
                continue;
            }

            $factor = is_numeric($fila['factor_base'] ?? null) ? (string) $fila['factor_base'] : '0';
            $salida[$indice] = self::costoLegible(Dinero::multiplicar($costoPorClave[(string) $fila['base']] ?? '0', $factor));
        }

        return $salida;
    }

    /**
     * "15.00" o "14.6875": cuatro decimales cuando los tiene (§8.3 #1), dos
     * cuando no.
     */
    private static function costoLegible(string $costo): string
    {
        $cuatro = Dinero::redondear($costo, 4);

        return preg_replace('/(\.\d\d)0{1,2}$/', '$1', $cuatro) ?? $cuatro;
    }

    /**
     * "20", "12.5": sin ceros de más. Pasa por bcmath porque el campo
     * numérico llega como número (20.0) y recortar ceros a "20" dejaría "2".
     */
    private static function porcentaje(string $valor): string
    {
        return rtrim(rtrim(Dinero::redondear($valor), '0'), '.');
    }

    /**
     * La matriz lista para GuardarMatrizVariantesService (5-dic-2026).
     *
     * Con inventario el código del producto queda en la principal (la
     * libra). Los empaques sin código propio comparten ese, y la caja
     * pregunta la presentación al escanearlo. El empaque que trae el suyo por
     * fuera (la caja de un sabor, 6-dic-2026) lo guarda en su fila y entra
     * directo. Un código que se borra no se pierde: baja a secundario y sigue
     * escaneando, por si quedó alguna etiqueta impresa.
     *
     * @param array<string, mixed> $data el estado del formulario
     *
     * @return array<int|string, mixed>
     */
    public static function matrizParaGuardar(array $data): array
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = is_array($data['matriz'] ?? null) ? $data['matriz'] : [];

        // Sin precio escrito va en 0: lo que solo se compra, y en el súper lo
        // que espera la primera entrada para sacarlo de su ganancia. La caja
        // no vende nada a L 0.00.
        foreach ($matriz as $indice => $fila) {
            if (is_array($fila) && ! is_numeric($fila['precio_venta'] ?? null) && (! (bool) ($fila['se_vende'] ?? true) || self::formularioSimple())) {
                $matriz[$indice]['precio_venta'] = '0.00';
            }
        }

        // La caja surtida no lleva existencia propia: sale de lo que trae.
        if ((bool) ($data['es_surtido'] ?? false)) {
            foreach ($matriz as $indice => $fila) {
                if (is_array($fila)) {
                    $matriz[$indice]['controla_existencia'] = false;
                }
            }
        }

        // Con sabores cada fila trae su código: no hay uno de arriba (6-dic-2026).
        if (! Negocio::actual()->usa('inventario') || ! array_key_exists('codigo_producto', $data) || self::conSabores($matriz)) {
            return $matriz;
        }

        $principal = self::indicePrincipal($matriz);

        foreach ($matriz as $indice => $fila) {
            if (! is_array($fila)) {
                continue;
            }

            if ($indice === $principal) {
                $matriz[$indice]['codigo'] = is_string($data['codigo_producto']) ? $data['codigo_producto'] : '';
            } elseif (filled($fila['base'] ?? null)) {
                // 6-dic-2026: el suyo (la caja de un sabor) o vacío.
                $matriz[$indice]['codigo'] = is_string($fila['codigo'] ?? null) ? $fila['codigo'] : '';
            }
        }

        return $matriz;
    }

    /**
     * La fila principal: la primera que no es empaque de otra.
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function indicePrincipal(array $matriz): int|string|null
    {
        foreach ($matriz as $indice => $fila) {
            if (is_array($fila) && blank($fila['base'] ?? null)) {
                return $indice;
            }
        }

        return null;
    }

    /**
     * §9.F2 para el código del producto: si ya lo tiene otro producto, se
     * dice cuál antes de guardar.
     */
    private static function reglaDeCodigoDelProducto(Get $get, ?Producto $record): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            /** @var array<int|string, mixed> $matriz */
            $matriz = (array) ($get('matriz') ?? []);
            $principal = self::indicePrincipal($matriz);
            $fila = $principal !== null && is_array($matriz[$principal]) ? $matriz[$principal] : [];
            $varianteId = $fila['variante_id'] ?? null;

            if (self::esOtroCodigo($matriz, CodigoBarras::normalizar($value))) {
                $fail('Ese código está entre los otros códigos: quitalo de ahí primero.');

                return;
            }

            // Los códigos del MISMO producto no son conflicto: la arroba
            // puede tener uno viejo que ahora pasa a ser el de todos.
            $mensaje = app(CodigosDeBarraService::class)->conflicto($value, is_numeric($varianteId) ? (int) $varianteId : null);
            $propio = $record instanceof Producto && $record->exists && CodigoBarra::query()
                ->where('codigo', CodigoBarras::normalizar($value))
                ->whereHas('variante', fn ($q) => $q->where('producto_id', $record->id))
                ->exists();

            if ($mensaje !== null && ! $propio) {
                $fail($mensaje);
            }
        };
    }

    /**
     * El código de una fila (6-dic-2026): la unidad de cada sabor, la caja de
     * un sabor. El mismo que su base (o que el del producto) es «sin código
     * propio»; uno que ya tiene otra fila u otro producto se rechaza diciendo
     * cuál, antes de guardar.
     */
    private static function reglaDeCodigoDeEmpaque(Get $get): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            $codigo = CodigoBarras::normalizar($value);
            /** @var array<int|string, mixed> $matriz */
            $matriz = (array) ($get('../../matriz') ?? []);
            $conSabores = self::conSabores($matriz);
            $delProducto = $get('../../codigo_producto');
            $delProducto = ! $conSabores && is_string($delProducto) ? CodigoBarras::normalizar($delProducto) : '';

            if (filled($get('base'))) {
                $deLaBase = $conSabores ? self::codigoDeFila($get, (string) $get('base')) : $delProducto;

                if ($deLaBase !== '' && $deLaBase === $codigo) {
                    return;
                }
            }

            if ($delProducto !== '' && $delProducto === $codigo) {
                $fail('Ese es el código del producto, arriba.');

                return;
            }

            $principal = $conSabores ? null : self::indicePrincipal($matriz);

            foreach ($matriz as $indice => $fila) {
                // Sin sabores, el código de la principal es el de arriba.
                if (! is_array($fila) || $indice === $principal || (string) ($fila['clave'] ?? '') === (string) $get('clave')) {
                    continue;
                }

                if (is_string($fila['codigo'] ?? null) && CodigoBarras::normalizar($fila['codigo']) === $codigo) {
                    $fail('Ese código ya está en otra fila de este producto.');

                    return;
                }
            }

            $varianteId = $get('variante_id');
            $mensaje = app(CodigosDeBarraService::class)->conflicto($codigo, is_numeric($varianteId) ? (int) $varianteId : null);

            if ($mensaje !== null) {
                $fail($mensaje);
            }
        };
    }

    /**
     * El código de otra fila de la matriz, normalizado. '' si no tiene.
     */
    private static function codigoDeFila(Get $get, string $clave): string
    {
        foreach ((array) ($get('../../matriz') ?? []) as $fila) {
            if (is_array($fila) && (string) ($fila['clave'] ?? '') === $clave) {
                return is_string($fila['codigo'] ?? null) ? CodigoBarras::normalizar($fila['codigo']) : '';
            }
        }

        return '';
    }

    /**
     * El nombre de otra fila de la matriz, por su clave: «Libra».
     */
    private static function nombreDeFila(Get $get, string $clave): string
    {
        foreach ((array) ($get('../../matriz') ?? []) as $fila) {
            if (is_array($fila) && (string) ($fila['clave'] ?? '') === $clave) {
                return is_string($fila['nombre'] ?? null) && $fila['nombre'] !== '' ? $fila['nombre'] : 'la principal';
            }
        }

        return 'la principal';
    }

    /**
     * Al elegir el tipo: la PRIMERA presentación de cada atributo ya marcada.
     * Casi todo se vende por unidad o por libra; el fardo se marca a mano. Los
     * sabores no: se escriben (6-dic-2026).
     *
     * @return array<int, list<int>>
     */
    private static function valoresIniciales(mixed $tipoProductoId): array
    {
        if (! is_numeric($tipoProductoId)) {
            return [];
        }

        $tipo = TipoProducto::with('atributosDeVariante.valores')->find((int) $tipoProductoId);

        if (! $tipo instanceof TipoProducto) {
            return [];
        }

        $valores = [];

        foreach ($tipo->atributosDeVariante as $atributo) {
            $primero = $atributo->valores_libres ? null : $atributo->valores->first();

            if ($primero instanceof AtributoValor) {
                $valores[$atributo->id] = [$primero->id];
            }
        }

        return $valores;
    }

    /**
     * Los campos de sabores del tipo, vacíos: [atributo => []]. Livewire
     * necesita la llave para enlazar el campo (6-dic-2026).
     *
     * @return array<int, list<string>>
     */
    private static function saboresIniciales(mixed $tipoProductoId): array
    {
        if (! is_numeric($tipoProductoId)) {
            return [];
        }

        return Atributo::query()
            ->where('tipo_producto_id', (int) $tipoProductoId)
            ->where('genera_variante', true)
            ->where('valores_libres', true)
            ->pluck('id')
            ->mapWithKeys(static fn (mixed $id): array => [(int) $id => []])
            ->all();
    }

    private static function crearMarca(string $nombre): int
    {
        $nombre = trim($nombre);
        $slug = Str::slug($nombre);

        if (Marca::query()->where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(4));
        }

        return Marca::query()->create(['nombre' => $nombre, 'slug' => $slug, 'activa' => true])->id;
    }

    /**
     * Un CheckboxList por cada atributo del tipo que genere variante, y un
     * campo de etiquetas para los que se escriben en el producto: los sabores
     * (6-dic-2026), que van primero porque la tabla se arma por sabor.
     *
     * Los atributos informativos (genera_variante = false) no aparecen aquí:
     * describen el producto, no multiplican el inventario (§8.2).
     *
     * @return array<int, CheckboxList|TagsInput>
     */
    private static function checkboxesDeAtributos(mixed $tipoProductoId): array
    {
        if (blank($tipoProductoId)) {
            return [];
        }

        $tipo = TipoProducto::with('atributosDeVariante.valores')->find($tipoProductoId);

        if (! $tipo instanceof TipoProducto) {
            return [];
        }

        $libres = $tipo->atributosDeVariante->filter(fn (Atributo $a): bool => $a->valores_libres);
        $fijos = $tipo->atributosDeVariante->reject(fn (Atributo $a): bool => $a->valores_libres);

        // Un solo atributo (la Presentación de la abarrotería) va a lo ancho,
        // con todas sus opciones en una o dos filas. Con varios (Tamaño y
        // Temperatura de la cafetería), una columna cada uno.
        $unoSolo = $fijos->count() === 1;

        $campos = $libres
            ->map(fn (Atributo $atributo): TagsInput => TagsInput::make("libres.{$atributo->id}")
                ->label($atributo->nombre)
                ->label('¿Viene en varios sabores o variedades?')
                ->placeholder('Escribí el sabor y Enter: Vainilla, Fresa…')
                ->suggestions($atributo->valores->pluck('valor')->all())
                ->splitKeys(['Tab', ','])
                ->reorderable()
                ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
                ->helperText('Opcional. Cada sabor lleva su código y su existencia. Lo que pongás en el primero (precio, cuántas trae la caja) lo toman los demás.')
                ->columnSpanFull()
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($atributo): void {
                    // Con la tienda en mayúsculas, la etiqueta también: «VAINILLA».
                    if (Mayusculas::activas() && is_array($state)) {
                        $set("libres.{$atributo->id}", array_values(array_map(
                            static fn (mixed $sabor): string => mb_strtoupper((string) $sabor, 'UTF-8'),
                            $state,
                        )));
                    }

                    self::recalcularMatriz($get, $set);
                })
                ->dehydrated(false))
            ->values()
            ->all();

        foreach ($fijos as $atributo) {
            $campos[] = CheckboxList::make("valores.{$atributo->id}")
                ->label($unoSolo && Negocio::actual()->usa('inventario') ? '¿Cómo se vende?' : $atributo->nombre)
                ->helperText($unoSolo && Negocio::actual()->usa('inventario') ? 'Marcá cada forma: la unidad, la caja, el fardo… La caja de un sabor que trae su propio código lo lleva en su fila.' : null)
                ->options($atributo->valores->pluck('valor', 'id')->all())
                ->columns($unoSolo ? ['default' => 2, 'sm' => 4, 'xl' => 7] : 2)
                ->columnSpan($unoSolo ? 'full' : 1)
                ->gridDirection('row')
                // Cada casilla agrega o quita su fila al instante; lo escrito
                // en las demás filas se conserva (recalcularMatriz).
                ->live()
                ->afterStateUpdated(function (Get $get, Set $set): void {
                    self::recalcularMatriz($get, $set);
                })
                ->dehydrated(false);
        }

        return $campos;
    }

    /**
     * Los sabores escritos, como ids de atributo_valores, en el orden en que
     * se escribieron: [atributo => [Vainilla, Chocolate, Fresa]]. El que no
     * existe se crea (GenerarVariantesService::valorLibre).
     *
     * @return list<list<int>>
     */
    private static function gruposDeSabores(mixed $libres): array
    {
        $grupos = [];
        $servicio = app(GenerarVariantesService::class);

        foreach ((array) $libres as $atributoId => $nombres) {
            $ids = [];

            foreach ((array) $nombres as $nombre) {
                $id = is_numeric($atributoId) && is_string($nombre) ? $servicio->valorLibre((int) $atributoId, $nombre) : null;

                if ($id !== null) {
                    $ids[$id] = $id;
                }
            }

            if ($ids !== []) {
                $grupos[] = array_values($ids);
            }
        }

        return $grupos;
    }

    /**
     * Recalcula la matriz conservando lo que la dueña ya escribió.
     *
     * Conservar por clave es el punto: si marcó 3 tamaños, escribió los
     * precios y después agrega un cuarto, los tres primeros no se pierden.
     *
     * Con sabores (6-dic-2026) la tabla es sabor × presentación: Vainilla ·
     * Unidad, Vainilla · Caja, Chocolate · Unidad… El sabor nuevo copia del
     * primero el precio, la ganancia y cuántas trae cada caja ("copian y se
     * editan"); el código no, cada sabor trae el suyo. Si el producto ya
     * existía sin sabores, sus filas pasan al PRIMER sabor con su existencia.
     */
    private static function recalcularMatriz(Get $get, Set $set): void
    {
        /** @var array<int|string, array<int, int|string>> $seleccion */
        $seleccion = $get('valores') ?? [];

        $sabores = self::gruposDeSabores($get('libres'));
        $grupos = $sabores;

        foreach ($seleccion as $ids) {
            $ids = array_values(array_filter((array) $ids));

            if ($ids !== []) {
                $grupos[] = array_map(intval(...), $ids);
            }
        }

        $deSabor = array_flip($sabores[0] ?? []);

        /** @var array<int, array<string, mixed>> $previas */
        $previas = $get('matriz') ?? [];
        $porClave = [];

        foreach ($previas as $fila) {
            if (is_array($fila) && isset($fila['clave'])) {
                $porClave[(string) $fila['clave']] = $fila;
            }
        }

        // El producto que ya tenía filas sin sabor: pasan al primer sabor.
        $primero = $sabores[0][0] ?? null;

        if ($primero !== null && ! self::conSabores($previas)) {
            foreach ($previas as $fila) {
                if (! is_array($fila) || ! isset($fila['clave'])) {
                    continue;
                }

                $clave = Variante::construirClaveAtributos([...self::idsDeClave((string) $fila['clave']), $primero]);
                $base = filled($fila['base'] ?? null)
                    ? Variante::construirClaveAtributos([...self::idsDeClave((string) $fila['base']), $primero])
                    : null;

                $porClave[$clave] ??= [...$fila, 'base' => $base, 'variedad' => $primero];
            }
        }

        $servicio = app(GenerarVariantesService::class);
        // La fila nueva toma el ISV que ya se eligió arriba para el producto.
        $tasaGeneral = is_numeric($get('tasa_isv_general')) ? (string) $get('tasa_isv_general') : self::tasaGeneral();

        $filas = [];

        foreach ($servicio->previsualizar($grupos) as $combinacion) {
            $clave = $combinacion['clave'];
            $sabor = null;

            foreach ($combinacion['valores'] as $valorId) {
                if (isset($deSabor[$valorId])) {
                    $sabor = $valorId;
                    break;
                }
            }

            // Solo se copia de una fila que ya estaba: una recién agregada
            // todavía no tiene cuántas trae (el sistema no adivina 12 o 24).
            $hermana = ! isset($porClave[$clave]) && $sabor !== null
                ? self::hermanaDe($filas, self::clavePresentacion($combinacion['valores'], $sabor))
                : null;
            $hermana = $hermana !== null && ! ($hermana['nueva'] ?? false) ? $hermana : null;

            $filas[] = [
                ...($porClave[$clave] ?? [
                    'variante_id'   => null,
                    'codigo'        => null,
                    'codigos_extra' => [],
                    'base'          => null,
                    'factor_base'   => $hermana['factor_base'] ?? '1',
                    'sku'           => null,
                    'precio_venta'  => $hermana['precio_venta'] ?? null,
                    // El costo inicial del sabor nuevo: el del primero.
                    'costo'      => $hermana['costo'] ?? '0',
                    'costo_fijo' => false,
                    'ganancia'   => $hermana['ganancia'] ?? null,
                    'tasa_isv'   => $tasaGeneral,
                    // El default lo decide el tipo de negocio: la cafetería no
                    // lleva existencias (C1), la abarrotería sí.
                    'controla_existencia' => is_bool($get('controla_existencia_general'))
                        ? $get('controla_existencia_general')
                        : Negocio::actual()->controlaExistenciaPorDefecto(),
                    'activo' => true,
                ]),
                'clave'    => $clave,
                'nombre'   => $combinacion['nombre'],
                'valores'  => $combinacion['valores'],
                'variedad' => $sabor,
                'nueva'    => ! isset($porClave[$clave]),
                'copiada'  => $hermana !== null,
            ];
        }

        $filas = self::engancharNuevasALaPrincipal($filas);

        // Los sabores toman del primero lo de cada presentación: cuántas trae
        // la caja, la ganancia y, con «mismo precio», el precio (paso 3).
        /** @var list<array<string, mixed>> $filas */
        $filas = array_values(self::alinearSabores($filas, self::mismoPrecio($get)));

        foreach (self::costosDeEmpaques($filas) as $indice => $costo) {
            $filas[$indice]['costo'] = $costo;
        }

        // La caja surtida cuesta lo que trae: no se escribe (6-dic-2026).
        if ((bool) $get('es_surtido')) {
            $costo = self::costoLegible(app(SurtidoService::class)->costoDe((array) ($get('componentes') ?? [])));

            foreach (array_keys($filas) as $indice) {
                $filas[$indice]['costo'] = $costo;
                $filas[$indice]['costo_fijo'] = true;
                $filas[$indice]['controla_existencia'] = false;
            }
        }

        $set('matriz', $filas);
    }

    /**
     * Los ids de atributo_valores que forman una clave: «5-301» → [5, 301].
     *
     * @return list<int>
     */
    private static function idsDeClave(string $clave): array
    {
        return $clave === '' ? [] : array_map(intval(...), explode('-', $clave));
    }

    /**
     * La fila del sabor anterior con la misma presentación: de ahí copia el
     * sabor nuevo su precio, ganancia y cuántas trae.
     *
     * @param list<array<string, mixed>> $filas
     *
     * @return array<string, mixed>|null
     */
    private static function hermanaDe(array $filas, string $presentacion): ?array
    {
        foreach ($filas as $fila) {
            if (is_numeric($fila['variedad'] ?? null) && self::clavePresentacion((array) ($fila['valores'] ?? []), $fila['variedad']) === $presentacion) {
                return $fila;
            }
        }

        return null;
    }

    /**
     * Con inventario, la presentación que se marca DESPUÉS de la primera casi
     * siempre es un empaque de ella: el fardo de la unidad, la arroba de la
     * libra (14-oct-2026). Queda enganchada y con «Cuántas trae» vacío y
     * obligatorio: el sistema no adivina si el fardo es de 12 o de 24. Si es
     * un producto aparte, se pone «No».
     *
     * Con sabores (6-dic-2026), cada caja se engancha a la unidad de SU sabor,
     * y el sabor nuevo trae cuántas tiene la caja del primero.
     *
     * Solo toca filas NUEVAS: lo que la dueña ya decidió no se mueve.
     *
     * @param list<array<string, mixed>> $filas
     *
     * @return list<array<string, mixed>>
     */
    private static function engancharNuevasALaPrincipal(array $filas): array
    {
        /** @var array<string, string> $principales por sabor ('' = sin sabor) */
        $principales = [];

        foreach ($filas as $fila) {
            $grupo = (string) self::idDeSabor($fila['variedad'] ?? null);

            if (! isset($principales[$grupo]) && blank($fila['base'] ?? null) && ! ($fila['nueva'] ?? false)) {
                $principales[$grupo] = (string) $fila['clave'];
            }
        }

        foreach ($filas as $fila) {
            $principales[(string) self::idDeSabor($fila['variedad'] ?? null)] ??= (string) $fila['clave'];
        }

        foreach ($filas as $i => $fila) {
            $esNueva = (bool) ($fila['nueva'] ?? false);
            $copiada = (bool) ($fila['copiada'] ?? false);
            unset($filas[$i]['nueva'], $filas[$i]['copiada']);

            $principal = $principales[(string) self::idDeSabor($fila['variedad'] ?? null)] ?? null;

            if (! $esNueva || $principal === null || (string) $fila['clave'] === $principal || ! Negocio::actual()->usa('inventario')) {
                continue;
            }

            $filas[$i]['base'] = $principal;
            $filas[$i]['factor_base'] = $copiada ? $fila['factor_base'] : null;
        }

        return $filas;
    }

    /**
     * Las otras filas de la matriz, para «Es empaque de» (13-oct-2026).
     *
     * Solo las que llevan su propia existencia: un fardo no puede descontar de
     * otro fardo. Van por CLAVE y no por id porque en un producto nuevo las
     * variantes todavía no existen; el servicio traduce al guardar.
     *
     * @return array<string, string>
     */
    private static function opcionesDeBase(Get $get): array
    {
        /** @var array<int|string, mixed> $filas */
        $filas = $get('../../matriz') ?? [];
        $propia = (string) $get('clave');
        $opciones = [];

        foreach ($filas as $fila) {
            if (! is_array($fila) || ! isset($fila['clave'])) {
                continue;
            }

            $clave = (string) $fila['clave'];

            // Un empaque es de SU sabor: la caja de Vainilla no descuenta de Fresa.
            if ($clave === $propia || filled($fila['base'] ?? null) || self::idDeSabor($fila['variedad'] ?? null) !== self::idDeSabor($get('variedad'))) {
                continue;
            }

            $nombre = is_string($fila['nombre'] ?? null) && $fila['nombre'] !== '' ? $fila['nombre'] : 'Única';

            // Con sabores el sabor ya se sabe: «Unidad», no «VAINILLA · Unidad».
            $opciones[$clave] = is_numeric($fila['variedad'] ?? null) && str_contains($nombre, ' · ')
                ? Str::after($nombre, ' · ')
                : $nombre;
        }

        return $opciones;
    }

    /**
     * §9.F2 en el formulario: un código de barras que ya tiene otro producto
     * se rechaza ANTES de guardar, diciendo cuál lo tiene. El servicio lo
     * vuelve a verificar; esto es para que la dueña lo vea en la celda y no
     * en un error genérico.
     */
    private static function reglaDeCodigo(Get $get): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            /*
             * El mismo código que su principal: es lo que se pidió (5-dic-2026),
             * un solo código para la libra, la arroba y el quintal. Se guarda
             * como «usa el de la principal» y la caja pregunta cuál.
             */
            if (filled($get('base')) && self::codigoDeFila($get, (string) $get('base')) === CodigoBarras::normalizar($value)) {
                return;
            }

            $varianteId = $get('variante_id');
            $mensaje = app(CodigosDeBarraService::class)->conflicto($value, is_numeric($varianteId) ? (int) $varianteId : null);

            if ($mensaje !== null) {
                $fail($mensaje);
            }
        };
    }

    /**
     * Convierte las variantes ya guardadas en filas de la matriz, para que al
     * editar un producto la dueña vea lo que ya existe y no una tabla vacía.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function matrizDesde(Variante ...$variantes): array
    {
        $filas = [];
        $promedios = self::promediosDe(array_values($variantes));

        foreach ($variantes as $variante) {
            /*
             * La principal con mercadería muestra el costo promedio del
             * inventario y no se edita: es el que usa el kardex. Sin
             * mercadería todavía, se escribe el costo inicial (5-dic-2026).
             */
            $promedio = $variante->variante_base_id === null ? ($promedios[$variante->id] ?? null) : null;

            $filas[] = [
                'variante_id' => $variante->id,
                'clave'       => $variante->clave_atributos,
                'nombre'      => $variante->nombre_variante,
                'valores'     => $variante->valores->pluck('id')->all(),
                'sku'         => $variante->sku,
                'codigo'      => $variante->codigoPrincipal?->codigo,
                ...self::otrosCodigosDe($variante),
                'base'                => $variante->base?->clave_atributos,
                'factor_base'         => $variante->factor_base,
                'precio_venta'        => $variante->precio_venta,
                'costo'               => self::costoLegible($promedio ?? $variante->costo),
                'costo_fijo'          => $promedio !== null,
                'ganancia'            => $variante->ganancia,
                'tasa_isv'            => $variante->tasa_isv,
                'controla_existencia' => $variante->controla_existencia,
                'activo'              => $variante->activo,
                'se_vende'            => $variante->se_vende,
                'se_compra'           => $variante->se_compra,
                'variedad'            => self::saborDe($variante)?->id,
            ];
        }

        foreach (self::costosDeEmpaques($filas) as $indice => $costo) {
            if (is_int($indice)) {
                $filas[$indice]['costo'] = $costo;
            }
        }

        return $filas;
    }

    /**
     * El costo promedio de cada variante principal en la tienda, si ya entró
     * mercadería. Una sola consulta.
     *
     * @param array<int, Variante> $variantes
     *
     * @return array<int, string>
     */
    private static function promediosDe(array $variantes): array
    {
        $ids = array_map(static fn (Variante $v): int => $v->id, array_filter($variantes, static fn (Variante $v): bool => $v->variante_base_id === null));
        $tiendaId = Tienda::query()->activas()->orderBy('id')->value('id');

        if ($ids === [] || ! is_numeric($tiendaId)) {
            return [];
        }

        return Existencia::query()
            ->where('tienda_id', $tiendaId)
            ->whereIn('variante_id', $ids)
            ->where('costo_promedio', '>', 0)
            ->pluck('costo_promedio', 'variante_id')
            ->map(static fn (mixed $costo): string => (string) $costo)
            ->all();
    }

    /**
     * El sabor de una variante: su valor de un atributo de valores libres.
     * Necesita `valores.atributo` cargado; si no, lo carga.
     */
    private static function saborDe(Variante $variante): ?AtributoValor
    {
        foreach ($variante->valores as $valor) {
            if ($valor->atributo instanceof Atributo && $valor->atributo->valores_libres) {
                return $valor;
            }
        }

        return null;
    }

    /**
     * Lo que el formulario dice de la caja surtida del producto con sabores,
     * para SurtidoService::guardarCajaDelProducto. Sin sabores no hay caja.
     *
     * @param array<string, mixed> $data el estado del formulario
     *
     * @return array{activa: bool, codigo: ?string, precio: ?string, trae: array<int|string, mixed>}
     */
    public static function cajaSurtidaDe(array $data): array
    {
        $matriz = is_array($data['matriz'] ?? null) ? $data['matriz'] : [];

        return [
            'activa' => (bool) ($data['surtida_activa'] ?? false) && count(self::saboresDe($matriz)) >= 2,
            'codigo' => is_string($data['surtida_codigo'] ?? null) ? $data['surtida_codigo'] : null,
            'precio' => is_numeric($data['surtida_precio'] ?? null) ? (string) $data['surtida_precio'] : null,
            'trae'   => is_array($data['surtida_trae'] ?? null) ? $data['surtida_trae'] : [],
        ];
    }

    /**
     * La caja surtida DENTRO del producto con sabores (6-dic-2026): "Malteada"
     * con Vainilla, Chocolate y Fresa, y su caja de 8 · 8 · 8 con su código y
     * su precio. Aparece con dos sabores o más. Al venderla sale de la unidad
     * de cada sabor; al recibirla, la entrada la abre en sus sabores.
     *
     * @return list<Component>
     */
    private static function camposDeCajaSurtida(): array
    {
        $conSabores = static fn (Get $get): bool => ! (bool) $get('es_surtido')
            && count(self::ordenDeSabores((array) ($get('matriz') ?? []))) >= 2;

        return [
            Hidden::make('surtida_variante_id')->dehydrated(false),

            // El recuadro punteado del diseño: es otra cosa que llega, no otro sabor.
            Group::make([
                Toggle::make('surtida_activa')
                    ->label('También llega en CAJA SURTIDA (varios sabores u olores en una caja)')
                    ->onColor('success')
                    ->dehydrated(false)
                    ->live()
                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                        if ((bool) $state) {
                            self::prepararCajaSurtida($get, $set);
                        }
                    })
                    ->rule(fn (Get $get): Closure => self::reglaDeCajaSurtida($get)),

                Grid::make(['default' => 1, 'md' => 3])
                    ->visible(fn (Get $get): bool => (bool) $get('surtida_activa'))
                    ->schema([
                        TextInput::make('surtida_codigo')
                            ->label('Código de la caja surtida')
                            ->maxLength(64)
                            ->placeholder('Escaneá el código de la caja')
                            ->extraInputAttributes(self::atributosDeEscaneo())
                            ->dehydrated(false)
                            // Es la última casilla: al salir, «Así queda» la cuenta.
                            ->live(onBlur: true)
                            ->rule(fn (Get $get): Closure => self::reglaDeCodigoDeSurtida($get)),
                        TextInput::make('surtida_total')
                            ->label('Trae')
                            ->numeric()
                            ->minValue(1)
                            ->suffix('en total')
                            ->placeholder('Ej. 24')
                            ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                            ->dehydrated(false)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Get $get, Set $set): void {
                                self::repartirCajaSurtida($get, $set);
                            }),
                        TextInput::make('surtida_precio')
                            ->label('Precio si se vende cerrada')
                            ->prefix('L')
                            ->inputMode('decimal')
                            ->rules(['numeric', 'min:0'])
                            // En el súper la caja surtida casi siempre solo se
                            // compra (14-dic-2026): sin precio, no sale en caja.
                            ->required(fn (): bool => ! self::formularioSimple())
                            ->helperText(fn (): ?string => self::formularioSimple() ? 'Vacío si solo se compra: no sale en caja.' : null)
                            ->placeholder('0.00')
                            ->dehydrated(false)
                            ->live(onBlur: true),
                        Fieldset::make('Lo normal que trae de cada sabor')
                            ->columnSpanFull()
                            ->columns(['default' => 2, 'sm' => 3, 'xl' => 4])
                            ->schema(fn (Get $get): array => self::camposDeLoQueTrae($get)),
                        Text::make(fn (Get $get): HtmlString => self::costoDeCajaSurtida($get))
                            ->columnSpanFull(),
                    ]),
            ])
                ->extraAttributes(['class' => 'space-y-4 rounded-xl border border-dashed border-primary-300 bg-primary-50/40 p-4 dark:border-primary-400/40 dark:bg-primary-400/5'])
                ->visible($conSabores),
        ];
    }

    /**
     * Un campo por sabor: «Vainilla 8», «Chocolate 8», «Fresa 8». Un sabor que
     * la caja no trae se deja vacío o en 0.
     *
     * @return list<TextInput>
     */
    private static function camposDeLoQueTrae(Get $get): array
    {
        $campos = [];

        foreach (self::saboresDe((array) ($get('matriz') ?? [])) as $id => $nombre) {
            $campos[] = TextInput::make("surtida_trae.{$id}")
                ->label($nombre)
                ->numeric()
                ->minValue(0)
                ->placeholder('0')
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->dehydrated(false)
                ->live(onBlur: true)
                // «Trae» es la suma: 12 de vainilla y 12 de fresa, 24.
                ->afterStateUpdated(function (Get $get, Set $set): void {
                    $total = '0';

                    foreach ((array) ($get('surtida_trae') ?? []) as $cantidad) {
                        $total = is_numeric($cantidad) ? Dinero::sumar($total, (string) $cantidad) : $total;
                    }

                    $set('surtida_total', Cantidad::formatear($total));
                });
        }

        return $campos;
    }

    /**
     * Lo que se sabe de cada sabor que trae la caja: su unidad en la tabla
     * (la fila del sabor sin empaque) y cuántas trae.
     *
     * @return list<array{costo: string, cantidad: string}>
     */
    private static function loQueTraeLaCaja(Get $get): array
    {
        $trae = (array) ($get('surtida_trae') ?? []);
        $partes = [];

        foreach ((array) ($get('matriz') ?? []) as $fila) {
            if (! is_array($fila) || filled($fila['base'] ?? null) || ! is_numeric($fila['variedad'] ?? null)) {
                continue;
            }

            $cantidad = $trae[(int) $fila['variedad']] ?? $trae[(string) $fila['variedad']] ?? null;

            if (is_numeric($cantidad) && Dinero::comparar((string) $cantidad, '0', Cantidad::ESCALA) > 0) {
                $partes[(int) $fila['variedad']] ??= [
                    'costo'    => is_numeric($fila['costo'] ?? null) ? (string) $fila['costo'] : '0',
                    'cantidad' => (string) $cantidad,
                ];
            }
        }

        return array_values($partes);
    }

    /**
     * «Costo L 120.00 · sugerido L 158.50»: lo que trae a costo de hoy, y con
     * la ganancia general, el precio que le corresponde.
     */
    private static function costoDeCajaSurtida(Get $get): HtmlString
    {
        $partes = self::loQueTraeLaCaja($get);
        $alRecibir = '<span class="mt-1 block text-gray-600 dark:text-gray-400">Al recibirla en Entradas te pregunta qué traía: parejo, solo de un sabor o como venga. No tiene existencia propia: suma a cada sabor.</span>';

        if ($partes === []) {
            return new HtmlString('<span class="block text-sm text-gray-500 dark:text-gray-400">Poné cuántas trae, o cuántas de cada sabor.'.$alRecibir.'</span>');
        }

        $costo = '0';
        $total = '0';

        foreach ($partes as $parte) {
            $costo = Dinero::sumar($costo, Dinero::multiplicar($parte['costo'], $parte['cantidad']));
            $total = Dinero::sumar($total, $parte['cantidad']);
        }

        $ganancia = self::gananciaDeLaCaja($get, $total);
        $tasa = is_numeric($get('tasa_isv_general')) ? (string) $get('tasa_isv_general') : self::tasaGeneral();
        $sugerido = is_numeric($ganancia) && Dinero::comparar($costo, '0') > 0
            ? ' · sugerido <strong class="tabular-nums">'.e(Dinero::formatear(PrecioSugeridoService::precioPara($costo, (string) $ganancia, $tasa))).'</strong>'
            : '';

        return new HtmlString(
            '<span class="block text-sm text-gray-700 dark:text-gray-300">Trae <strong class="tabular-nums">'.e(Cantidad::formatear($total)).'</strong>'
            .' · costo <strong class="tabular-nums">'.e(Dinero::formatear($costo)).'</strong>'.$sugerido.$alRecibir.'</span>'
        );
    }

    /**
     * La ganancia de la caja surtida (14-dic-2026: la caja de 24 al 11 % y la
     * surtida sugería con el 15 % de la unidad): la de la caja de un sabor
     * que trae lo mismo; si no hay, la del producto.
     */
    private static function gananciaDeLaCaja(Get $get, string $trae): mixed
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('matriz') ?? []);

        foreach (self::filasDePrecios($matriz) as $clave) {
            $fila = is_array($matriz[$clave] ?? null) ? $matriz[$clave] : [];

            if (filled($fila['base'] ?? null) && is_numeric($fila['factor_base'] ?? null) && is_numeric($fila['ganancia'] ?? null)
                && Dinero::comparar((string) $fila['factor_base'], $trae, Cantidad::ESCALA) === 0) {
                return $fila['ganancia'];
            }
        }

        return $get('ganancia');
    }

    /**
     * Encendida, la caja tiene que traer algo.
     */
    private static function reglaDeCajaSurtida(Get $get): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            if ((bool) $value && self::loQueTraeLaCaja($get) === []) {
                $fail('Decí cuántas trae de al menos un sabor.');
            }
        };
    }

    /**
     * §9.F2 para el código de la caja surtida: ni el de un sabor de este
     * producto ni el de otro producto.
     */
    private static function reglaDeCodigoDeSurtida(Get $get): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            if (! is_string($value) || trim($value) === '') {
                return;
            }

            $codigo = CodigoBarras::normalizar($value);

            foreach ((array) ($get('matriz') ?? []) as $fila) {
                if (is_array($fila) && is_string($fila['codigo'] ?? null) && CodigoBarras::normalizar($fila['codigo']) === $codigo) {
                    $fail('Ese código ya es de una fila de este producto.');

                    return;
                }
            }

            if (self::esOtroCodigo((array) ($get('matriz') ?? []), $codigo)) {
                $fail('Ese código está entre los otros códigos de este producto.');

                return;
            }

            $propia = $get('surtida_variante_id');
            $mensaje = app(CodigosDeBarraService::class)->conflicto($codigo, is_numeric($propia) ? (int) $propia : null);

            if ($mensaje !== null) {
                $fail($mensaje);
            }
        };
    }

    /**
     * Los otros códigos de la variante (6-dic-2026), solo si vienen cargados:
     * sin la clave, al guardar quedan como estaban.
     *
     * @return array{codigos_extra?: list<string>}
     */
    private static function otrosCodigosDe(Variante $variante): array
    {
        if (! $variante->relationLoaded('codigosBarra')) {
            return [];
        }

        $otros = [];

        foreach ($variante->codigosBarra->sortBy('id') as $codigo) {
            if (! $codigo->es_principal) {
                $otros[] = $codigo->codigo;
            }
        }

        return ['codigos_extra' => $otros];
    }

    /**
     * Estado inicial del formulario al EDITAR: la matriz con lo ya guardado y
     * los checkboxes marcados. Sin esto la dueña abre un producto con tres
     * tamaños y ve una tabla vacía, como si no existieran.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function estadoDesde(array $data, Producto $producto): array
    {
        $todas = $producto->variantes()
            ->with(['valores.atributo:id,valores_libres', 'codigoPrincipal', 'codigosBarra:id,variante_id,codigo,es_principal', 'base', 'componentes'])
            ->orderBy('id')
            ->get();

        // La caja surtida de un producto con sabores no va en la tabla: tiene
        // su propio recuadro (6-dic-2026).
        $surtidaInterna = $todas->firstWhere('clave_atributos', Variante::CLAVE_SURTIDA);

        // Los sabores en el orden en que se crearon.
        $ordenDeSabor = [];

        foreach ($todas as $variante) {
            $sabor = self::saborDe($variante);

            if ($sabor !== null && ! isset($ordenDeSabor[$sabor->id])) {
                $ordenDeSabor[$sabor->id] = count($ordenDeSabor);
            }
        }

        // Por sabor; en cada uno la principal primero y los empaques de chico
        // a grande: libra, arroba, quintal. Así se lee de arriba abajo.
        // Con inventario, lo apagado no sale: marcado = se vende; volver a
        // marcarlo lo enciende (6-dic-2026).
        $inventario = Negocio::actual()->usa('inventario');
        $variantes = $todas
            ->reject(static fn (Variante $v): bool => $v->clave_atributos === Variante::CLAVE_SURTIDA || ($inventario && ! $v->activo))
            ->sortBy([
                static fn (Variante $a, Variante $b): int => ($ordenDeSabor[self::saborDe($a)->id ?? 0] ?? -1) <=> ($ordenDeSabor[self::saborDe($b)->id ?? 0] ?? -1),
                static fn (Variante $a, Variante $b): int => ($a->variante_base_id !== null) <=> ($b->variante_base_id !== null),
                static fn (Variante $a, Variante $b): int => Dinero::comparar($a->factor_base, $b->factor_base),
            ])
            ->values();

        $data['matriz'] = self::matrizDesde(...$variantes->all());
        $principal = self::indicePrincipal($data['matriz']);
        $data['codigo_producto'] = $principal !== null ? ($data['matriz'][$principal]['codigo'] ?? null) : null;
        $data['otros_codigos'] = collect($data['matriz'])->contains(static fn (array $fila): bool => filled($fila['codigos_extra'] ?? null));
        $data['tasa_isv_general'] = (string) ($variantes->first()->tasa_isv ?? self::tasaGeneral());
        $data['controla_existencia_general'] = (bool) ($variantes->first()->controla_existencia ?? Negocio::actual()->controlaExistenciaPorDefecto());

        // El costo inicial se ve como se escribe: con ISV (10-dic-2026).
        if (Negocio::actual()->costoConIsv()) {
            foreach ($data['matriz'] as $indice => $fila) {
                $data['matriz'][$indice]['costo_isv'] = is_numeric($fila['costo'] ?? null) && Dinero::comparar((string) $fila['costo'], '0') > 0
                    ? self::costoLegible(CostoConIsv::paraMostrar($fila['costo'], $fila['tasa_isv'] ?? self::tasaGeneral()))
                    : null;
            }
        }

        // La caja surtida: qué trae, y su costo es ese (6-dic-2026).
        $data['es_surtido'] = TipoProducto::esSurtido($producto->tipo_producto_id);
        $data['componentes'] = [];

        if ($data['es_surtido']) {
            $surtida = $principal !== null && is_numeric($data['matriz'][$principal]['variante_id'] ?? null)
                ? $variantes->firstWhere('id', (int) $data['matriz'][$principal]['variante_id'])
                : null;

            foreach ($surtida instanceof Variante ? $surtida->componentes()->get() : [] as $componente) {
                $data['componentes'][(string) Str::uuid()] = [
                    'componente_id' => $componente->componente_id,
                    'cantidad'      => Cantidad::formatear($componente->cantidad),
                    'medida'        => $componente->medida !== null ? Cantidad::formatear($componente->medida) : null,
                ];
            }

            $costo = self::costoLegible(app(SurtidoService::class)->costoDe($data['componentes']));

            foreach (array_keys($data['matriz']) as $indice) {
                $data['matriz'][$indice]['costo'] = $costo;
                $data['matriz'][$indice]['costo_fijo'] = true;
            }
        }

        $seleccion = [];
        $libres = [];

        foreach ($variantes as $variante) {
            foreach ($variante->valores as $valor) {
                // Los sabores van en su campo de etiquetas, por nombre.
                if ($valor->atributo instanceof Atributo && $valor->atributo->valores_libres) {
                    $libres[$valor->atributo_id][$valor->id] = $valor->valor;

                    continue;
                }

                $seleccion[$valor->atributo_id][] = $valor->id;
            }
        }

        $data['valores'] = array_map(
            static fn (array $ids): array => array_values(array_unique($ids)),
            $seleccion
        );
        $data['libres'] = array_replace(
            self::saboresIniciales($producto->tipo_producto_id),
            array_map(static fn (array $nombres): array => array_values($nombres), $libres),
        );

        // La caja surtida del producto con sabores (6-dic-2026).
        $data['surtida_activa'] = $surtidaInterna instanceof Variante && $surtidaInterna->activo;
        $data['surtida_variante_id'] = $surtidaInterna?->id;
        $data['surtida_codigo'] = $surtidaInterna?->codigoPrincipal?->codigo;
        $data['surtida_precio'] = $surtidaInterna?->precio_venta;
        $data['surtida_trae'] = [];

        if ($surtidaInterna instanceof Variante) {
            $saborDeVariante = $variantes->mapWithKeys(static fn (Variante $v): array => [$v->id => self::saborDe($v)?->id]);

            foreach ($surtidaInterna->componentes as $componente) {
                $sabor = $saborDeVariante[$componente->componente_id] ?? null;

                if ($sabor !== null) {
                    $data['surtida_trae'][$sabor] = Cantidad::formatear($componente->cantidad);
                }
            }
        }

        // Los pasos (6-dic-2026): si tiene sabores, si van al mismo precio y
        // cuántas trae la caja surtida en total.
        $data['con_sabores'] = array_filter($data['libres']) !== [] ? 'varios' : 'uno';
        $data['mismo_precio'] = self::todosAlMismoPrecio($data['matriz']);
        $data['surtida_total'] = $data['surtida_trae'] !== []
            ? Cantidad::formatear(array_reduce($data['surtida_trae'], static fn (string $suma, string $c): string => Dinero::sumar($suma, $c), '0'))
            : null;
        $data['elegir_tipo'] = false;

        // El formulario del súper (14-dic-2026): las marcas de cada
        // presentación, el costo de arriba como se escribe y los sabores.
        $data['marcas'] = self::marcasDesde($data['matriz'], $producto->tipo_producto_id);
        $data['mas_presentaciones'] = false;
        $data['sabores_on'] = $data['con_sabores'] === 'varios';

        $data['fotos'] = app(GuardarImagenesService::class)->rutasDe($producto);

        return $data;
    }

    /**
     * ¿Cada presentación cuesta lo mismo en todos los sabores? Así abre el
     * interruptor de «mismo precio» al editar.
     *
     * @param array<int|string, mixed> $matriz
     */
    private static function todosAlMismoPrecio(array $matriz): bool
    {
        $precios = [];

        foreach ($matriz as $fila) {
            if (! is_array($fila) || ! is_numeric($fila['variedad'] ?? null) || ! is_numeric($fila['precio_venta'] ?? null)) {
                continue;
            }

            $presentacion = self::clavePresentacion((array) ($fila['valores'] ?? []), $fila['variedad']);
            $precio = (string) $fila['precio_venta'];

            if (isset($precios[$presentacion]) && Dinero::comparar($precios[$presentacion], $precio) !== 0) {
                return false;
            }

            $precios[$presentacion] = $precio;
        }

        return true;
    }
}
