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
use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\ImageOptimizer;
use App\Support\Negocio;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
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
        return $schema->components([
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make([self::seccionProducto()])
                        ->columnSpan(['lg' => 2]),
                    Group::make([self::seccionVenta(), self::seccionFotos()])
                        ->columnSpan(['lg' => 1]),
                ]),

            self::seccionPresentaciones(),
        ]);
    }

    private static function seccionProducto(): Section
    {
        return Section::make('Producto')
            ->icon('heroicon-o-cube')
            ->columns(['default' => 1, 'md' => 2])
            ->schema([
                TextInput::make('nombre')
                    ->label('Nombre')
                    ->required()
                    ->maxLength(255)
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
                        $set('valores', self::valoresIniciales($state));
                        $set('matriz', []);
                        self::recalcularMatriz($get, $set);
                    })
                    // Cambiar el tipo después de tener variantes las dejaría
                    // apuntando a atributos de otro tipo (§10.3).
                    ->disabledOn('edit')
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
                        TextInput::make('nombre')->label('Nombre de la marca')->required()->maxLength(255),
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
                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Libra o kilo dejan vender con decimales: 1.5 lb.'),

                Textarea::make('descripcion')
                    ->label('Descripción')
                    ->rows(2)
                    ->autosize()
                    ->maxLength(1000)
                    ->hintIcon('heroicon-o-information-circle', tooltip: 'Opcional. Sale en el catálogo público.')
                    ->placeholder(fn (): string => Negocio::actual()->texto('ejemplo_descripcion'))
                    ->columnSpanFull(),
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
                    ->visible(fn (): bool => Negocio::actual()->usa('inventario')),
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
            ->schema([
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
            ]);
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
                            ->label('Código de barras')
                            ->maxLength(64)
                            ->placeholder('Escaneá el código')
                            ->dehydrated(false)
                            ->prefixIcon('heroicon-o-qr-code')
                            ->hintIcon('heroicon-o-information-circle', tooltip: 'Uno para todas las presentaciones: al escanearlo, la caja pregunta cuál se lleva.')
                            ->extraInputAttributes(['x-on:keydown.enter.prevent' => '', 'class' => 'font-mono'])
                            ->rule(fn (Get $get, ?Producto $record): Closure => self::reglaDeCodigoDelProducto($get, $record))
                            ->visible(fn (): bool => Negocio::actual()->usa('inventario')),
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
                TableColumn::make(Negocio::actual()->texto('columna_variante'))->width('17%')->alignment(Alignment::Start),
                TableColumn::make('Es empaque de')->width('14%')->alignment(Alignment::Start),
                TableColumn::make('Cuántas trae')->width('10%')->alignment(Alignment::End),
                TableColumn::make('Costo')->width('11%')->alignment(Alignment::End),
                TableColumn::make('Ganancia %')->width('10%')->alignment(Alignment::End),
                TableColumn::make('Sugerido')->width('12%')->alignment(Alignment::End),
                TableColumn::make('Precio venta')->width('13%')->alignment(Alignment::End)->markAsRequired(),
                TableColumn::make('Activa')->width('7%')->alignment(Alignment::Center),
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
                    ->afterStateUpdated(function (Get $get, Set $set): void {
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
            ->afterStateUpdated(function (Get $get, Set $set) use ($inventario): void {
                if ($inventario) {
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
                ->afterStateUpdated(function (Get $get, Set $set): void {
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
            ->live(onBlur: true);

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

        /** @var array<int|string, mixed> $matriz */
        $matriz = (array) ($get('../../matriz') ?? []);
        $principal = self::indicePrincipal($matriz);
        $fila = $principal !== null && is_array($matriz[$principal]) ? $matriz[$principal] : [];

        return isset($fila['clave']) && (string) $fila['clave'] === (string) $get('clave');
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
        $origen = filled($get('base'))
            ? self::nombreDeFila($get, (string) $get('base')).' × '.Cantidad::formatear(is_numeric($get('factor_base')) ? (string) $get('factor_base') : '0')
            : 'Promedio del inventario';

        return new HtmlString(
            '<span class="block whitespace-nowrap text-end text-sm font-semibold tabular-nums text-gray-950 dark:text-white" title="'.e($origen).'">'
            .e(Dinero::formatearCosto($costo)).'</span>'
        );
    }

    /**
     * El sugerido de una fila: su costo × (1 + su ganancia o la general) ×
     * (1 + ISV), redondeado hacia arriba a L 0.50. Null sin costo o sin
     * ganancia.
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
     * Con inventario el código de barras es UNO, del producto: queda en la
     * principal (la libra) y los empaques se guardan sin código propio, así
     * la caja pregunta la presentación al escanearlo. Un código viejo de la
     * arroba no se borra: baja a secundario y sigue escaneando como arroba,
     * por si quedó alguna etiqueta impresa.
     *
     * @param array<string, mixed> $data el estado del formulario
     *
     * @return array<int|string, mixed>
     */
    public static function matrizParaGuardar(array $data): array
    {
        /** @var array<int|string, mixed> $matriz */
        $matriz = is_array($data['matriz'] ?? null) ? $data['matriz'] : [];

        if (! Negocio::actual()->usa('inventario') || ! array_key_exists('codigo_producto', $data)) {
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
                $matriz[$indice]['codigo'] = '';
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
     * Casi todo se vende por unidad o por libra; el fardo se marca a mano.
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
            $primero = $atributo->valores->first();

            if ($primero instanceof AtributoValor) {
                $valores[$atributo->id] = [$primero->id];
            }
        }

        return $valores;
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
     * Un CheckboxList por cada atributo del tipo que genere variante.
     *
     * Los atributos informativos (genera_variante = false) no aparecen aquí:
     * describen el producto, no multiplican el inventario (§8.2).
     *
     * @return array<int, CheckboxList>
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

        // Un solo atributo (la Presentación de la abarrotería) va a lo ancho,
        // con todas sus opciones en una o dos filas. Con varios (Tamaño y
        // Temperatura de la cafetería), una columna cada uno.
        $unoSolo = $tipo->atributosDeVariante->count() === 1;

        return $tipo->atributosDeVariante
            ->map(fn (Atributo $atributo): CheckboxList => CheckboxList::make("valores.{$atributo->id}")
                ->label($atributo->nombre)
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
                ->dehydrated(false))
            ->all();
    }

    /**
     * Recalcula la matriz conservando lo que la dueña ya escribió.
     *
     * Conservar por clave es el punto: si marcó 3 tamaños, escribió los
     * precios y después agrega un cuarto, los tres primeros no se pierden.
     */
    private static function recalcularMatriz(Get $get, Set $set): void
    {
        /** @var array<int|string, array<int, int|string>> $seleccion */
        $seleccion = $get('valores') ?? [];

        $grupos = [];

        foreach ($seleccion as $ids) {
            $ids = array_values(array_filter((array) $ids));

            if ($ids !== []) {
                $grupos[] = array_map(intval(...), $ids);
            }
        }

        /** @var array<int, array<string, mixed>> $previas */
        $previas = $get('matriz') ?? [];
        $porClave = [];

        foreach ($previas as $fila) {
            if (is_array($fila) && isset($fila['clave'])) {
                $porClave[(string) $fila['clave']] = $fila;
            }
        }

        $servicio = app(GenerarVariantesService::class);
        // La fila nueva toma el ISV que ya se eligió arriba para el producto.
        $tasaGeneral = is_numeric($get('tasa_isv_general')) ? (string) $get('tasa_isv_general') : self::tasaGeneral();

        $filas = [];

        foreach ($servicio->previsualizar($grupos) as $combinacion) {
            $clave = $combinacion['clave'];

            $filas[] = [
                ...($porClave[$clave] ?? [
                    'variante_id'  => null,
                    'codigo'       => null,
                    'base'         => null,
                    'factor_base'  => '1',
                    'sku'          => null,
                    'precio_venta' => null,
                    'costo'        => '0',
                    'costo_fijo'   => false,
                    'ganancia'     => null,
                    'tasa_isv'     => $tasaGeneral,
                    // El default lo decide el tipo de negocio: la cafetería no
                    // lleva existencias (C1), la abarrotería sí.
                    'controla_existencia' => is_bool($get('controla_existencia_general'))
                        ? $get('controla_existencia_general')
                        : Negocio::actual()->controlaExistenciaPorDefecto(),
                    'activo' => true,
                ]),
                'clave'   => $clave,
                'nombre'  => $combinacion['nombre'],
                'valores' => $combinacion['valores'],
                'nueva'   => ! isset($porClave[$clave]),
            ];
        }

        $filas = self::engancharNuevasALaPrincipal($filas);

        foreach (self::costosDeEmpaques($filas) as $indice => $costo) {
            $filas[$indice]['costo'] = $costo;
        }

        $set('matriz', $filas);
    }

    /**
     * Con inventario, la presentación que se marca DESPUÉS de la primera casi
     * siempre es un empaque de ella: el fardo de la unidad, la arroba de la
     * libra (14-oct-2026). Queda enganchada y con «Cuántas trae» vacío y
     * obligatorio: el sistema no adivina si el fardo es de 12 o de 24. Si es
     * un producto aparte, se pone «No».
     *
     * Solo toca filas NUEVAS: lo que la dueña ya decidió no se mueve.
     *
     * @param list<array<string, mixed>> $filas
     *
     * @return list<array<string, mixed>>
     */
    private static function engancharNuevasALaPrincipal(array $filas): array
    {
        $principal = null;

        foreach ($filas as $fila) {
            if (blank($fila['base'] ?? null) && ! ($fila['nueva'] ?? false)) {
                $principal = (string) $fila['clave'];
                break;
            }
        }

        $principal ??= isset($filas[0]) ? (string) $filas[0]['clave'] : null;

        foreach ($filas as $i => $fila) {
            $esNueva = (bool) ($fila['nueva'] ?? false);
            unset($filas[$i]['nueva']);

            if (! $esNueva || $principal === null || (string) $fila['clave'] === $principal || ! Negocio::actual()->usa('inventario')) {
                continue;
            }

            $filas[$i]['base'] = $principal;
            $filas[$i]['factor_base'] = null;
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

            if ($clave === $propia || filled($fila['base'] ?? null)) {
                continue;
            }

            $opciones[$clave] = is_string($fila['nombre'] ?? null) && $fila['nombre'] !== '' ? $fila['nombre'] : 'Única';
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
                'variante_id'         => $variante->id,
                'clave'               => $variante->clave_atributos,
                'nombre'              => $variante->nombre_variante,
                'valores'             => $variante->valores->pluck('id')->all(),
                'sku'                 => $variante->sku,
                'codigo'              => $variante->codigoPrincipal?->codigo,
                'base'                => $variante->base?->clave_atributos,
                'factor_base'         => $variante->factor_base,
                'precio_venta'        => $variante->precio_venta,
                'costo'               => self::costoLegible($promedio ?? $variante->costo),
                'costo_fijo'          => $promedio !== null,
                'ganancia'            => $variante->ganancia,
                'tasa_isv'            => $variante->tasa_isv,
                'controla_existencia' => $variante->controla_existencia,
                'activo'              => $variante->activo,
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
        // La principal primero y los empaques de chico a grande: libra,
        // arroba, quintal. Así se lee de arriba abajo.
        $variantes = $producto->variantes()->with(['valores', 'codigoPrincipal', 'base'])->get()
            ->sortBy([
                static fn (Variante $a, Variante $b): int => ($a->variante_base_id !== null) <=> ($b->variante_base_id !== null),
                static fn (Variante $a, Variante $b): int => Dinero::comparar($a->factor_base, $b->factor_base),
            ])
            ->values();

        $data['matriz'] = self::matrizDesde(...$variantes->all());
        $principal = self::indicePrincipal($data['matriz']);
        $data['codigo_producto'] = $principal !== null ? ($data['matriz'][$principal]['codigo'] ?? null) : null;
        $data['tasa_isv_general'] = (string) ($variantes->first()->tasa_isv ?? self::tasaGeneral());
        $data['controla_existencia_general'] = (bool) ($variantes->first()->controla_existencia ?? Negocio::actual()->controlaExistenciaPorDefecto());

        $seleccion = [];

        foreach ($variantes as $variante) {
            foreach ($variante->valores as $valor) {
                $seleccion[$valor->atributo_id][] = $valor->id;
            }
        }

        $data['valores'] = array_map(
            static fn (array $ids): array => array_values(array_unique($ids)),
            $seleccion
        );

        $data['fotos'] = app(GuardarImagenesService::class)->rutasDe($producto);

        return $data;
    }
}
