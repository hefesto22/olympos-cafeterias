<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Schemas;

use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\Marca;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\CodigosDeBarraService;
use App\Services\Catalogo\GenerarVariantesService;
use App\Services\Catalogo\GuardarImagenesService;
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
            ->description(fn (): string => 'Lo que la clienta ve en el '.Negocio::actual()->texto('catalogo').' y en el ticket.')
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
                    ->helperText(fn (string $operation): string => $operation === 'edit'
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
                    ->searchable()
                    // La ganancia sugerida de la categoría se ve en «Venta».
                    ->live(),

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
                    ->helperText(fn (): string => Negocio::actual()->texto('ayuda_marca')),

                Select::make('unidad_id')
                    ->label('Se vende por')
                    ->relationship('unidad', 'nombre')
                    ->required()
                    ->preload()
                    ->native(false)
                    ->default(fn (): ?int => Unidad::query()->where('nombre', 'Unidad')->value('id'))
                    ->helperText('Libra o kilo dejan vender con decimales: 1.5 lb.'),

                Textarea::make('descripcion')
                    ->label('Descripción')
                    ->rows(2)
                    ->autosize()
                    ->maxLength(1000)
                    ->helperText('Opcional. Sale en el catálogo público: nada de costos ni datos internos.')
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
                    ->helperText('Apagado, desaparece de la caja y del catálogo; el histórico se queda.'),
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
                    ->helperText('Menor número, más arriba.')
                    ->visible(fn (Get $get): bool => (bool) $get('publicar_en_catalogo')),
                /*
                 * Ganancia propia (3-dic-2026): manda sobre la de la
                 * categoría. Vacía = usa la de la categoría.
                 */
                TextInput::make('ganancia')
                    ->label('Ganancia sobre el costo')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(1000)
                    ->suffix('%')
                    ->placeholder(function (Get $get): string {
                        $ganancia = Categoria::query()->whereKey($get('categoria_id'))->value('ganancia');

                        return $ganancia === null ? 'Sin sugerencia' : 'La de la categoría: '.rtrim(rtrim((string) $ganancia, '0'), '.').' %';
                    })
                    ->helperText('Para sugerir el precio con cada compra. Vacía, usa la de la categoría.')
                    ->visible(fn (): bool => Negocio::actual()->usa('inventario')),
                /*
                 * Lotes con vencimiento (4-dic-2026): leche, embutidos,
                 * medicinas. La entrada pide la fecha y la venta saca primero
                 * lo que vence antes.
                 */
                Toggle::make('controla_vencimiento')
                    ->label('Controla vencimiento')
                    ->onColor('warning')
                    ->helperText('Al recibir mercadería pide la fecha de vencimiento; avisa 30 días antes.')
                    ->visible(fn (): bool => Negocio::actual()->usa('inventario')),
                TextInput::make('slug')
                    ->label('Enlace en el catálogo')
                    ->prefix('/')
                    ->required()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->helperText('Se llena solo con el nombre. Cambiarlo rompe los enlaces ya compartidos.'),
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
                    ->helperText('Hasta 6, de 4 MB. La primera es la de la tarjeta.'),
            ]);
    }

    private static function seccionPresentaciones(): Section
    {
        return Section::make(fn (): string => Negocio::actual()->usa('inventario') ? 'Presentaciones y precios' : 'Variantes y precios')
            ->description(fn (Get $get): string => match (true) {
                blank($get('tipo_producto_id'))      => 'Aparecen al elegir el tipo de producto.',
                Negocio::actual()->usa('inventario') => 'Marcá lo que vendés y ponele precio a cada fila (con ISV). Para un fardo: «Es empaque de» Unidad y «Cuántas trae» 12 — vender un fardo descuenta 12 unidades.',
                default                              => 'Marcá lo que vendés y ponele precio a cada fila (con ISV).',
            })
            ->icon('heroicon-o-table-cells')
            ->columnSpanFull()
            ->schema([
                Text::make('Primero elegí el tipo de producto, arriba.')
                    ->color('gray')
                    ->visible(fn (Get $get): bool => blank($get('tipo_producto_id'))),

                Grid::make(['default' => 1, 'md' => 2, 'xl' => 3])
                    ->schema(fn (Get $get): array => self::checkboxesDeAtributos($get('tipo_producto_id')))
                    ->key('checkboxes-atributos'),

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
                    ->visible(fn (Get $get): bool => filled($get('tipo_producto_id'))),
            ]);
    }

    /**
     * Las columnas de la matriz. Las de presentaciones e inventario solo salen
     * si el negocio lleva inventario: en la cafetería eran tres columnas
     * vacías que achicaban el precio (13-oct-2026).
     *
     * Los anchos están pensados para que el precio y el código se lean
     * enteros en una laptop de 1366 px, que es lo que hay en el mostrador.
     * El SKU salió de la tabla: lo genera el sistema, nadie lo escribe, y su
     * columna cortaba el código de barras, que es lo que sí se escanea. Sigue
     * viajando en la fila y se guarda igual.
     *
     * @return list<TableColumn>
     */
    private static function columnasDeMatriz(): array
    {
        $columnas = [
            TableColumn::make(Negocio::actual()->texto('columna_variante')),
            TableColumn::make('Código de barras')->width('10.5rem'),
            TableColumn::make('Precio venta')->width('6.5rem')->markAsRequired(),
            TableColumn::make('Costo')->width('6rem'),
            TableColumn::make('ISV')->width('7.5rem'),
        ];

        if (Negocio::actual()->usa('inventario')) {
            $columnas[] = TableColumn::make('Es empaque de')->width('9rem');
            $columnas[] = TableColumn::make('Cuántas trae')->width('6rem');
            $columnas[] = TableColumn::make('Inventario')->width('5.5rem')->alignment(Alignment::Center);
        }

        $columnas[] = TableColumn::make('Activa')->width('4.5rem')->alignment(Alignment::Center);

        return $columnas;
    }

    /**
     * Los campos, en el MISMO orden que columnasDeMatriz().
     *
     * Los de inventario que no se muestran igual viajan en el estado de la
     * fila (los arma recalcularMatriz / matrizDesde): esconder la columna no
     * apaga el control de existencia de nadie.
     *
     * @return list<Component>
     */
    private static function camposDeMatriz(): array
    {
        $campos = [
            TextInput::make('nombre')
                ->disabled()
                ->placeholder('Única'),
            /*
             * El lector termina con Enter, y un Enter en un formulario lo
             * guarda. Acá se intercepta: escanear el empaque llena la celda y
             * nada más (§9.F5).
             */
            TextInput::make('codigo')
                ->maxLength(64)
                ->placeholder('Escaneá')
                ->extraInputAttributes(['x-on:keydown.enter.prevent' => '', 'class' => 'font-mono'])
                ->rule(fn (Get $get): Closure => self::reglaDeCodigo($get)),
            TextInput::make('precio_venta')
                ->numeric()
                ->required()
                ->minValue(0)
                ->step('0.01')
                ->placeholder('0.00')
                ->extraInputAttributes(['class' => 'text-right tabular-nums font-semibold']),
            TextInput::make('costo')
                ->numeric()
                ->minValue(0)
                ->step('0.0001')
                ->placeholder('0.00')
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->default('0'),
            Select::make('tasa_isv')
                ->options([
                    '0.1500' => '15 %',
                    '0.1800' => '18 %',
                    '0.0000' => 'Exento',
                ])
                ->selectablePlaceholder(false)
                ->required()
                ->default('0.1500'),
        ];

        if (Negocio::actual()->usa('inventario')) {
            $campos[] = Select::make('base')
                ->options(fn (Get $get): array => self::opcionesDeBase($get))
                ->placeholder('No')
                ->live();
            $campos[] = TextInput::make('factor_base')
                ->numeric()
                ->minValue(0.001)
                ->default('1')
                ->placeholder('¿?')
                ->required(fn (Get $get): bool => filled($get('base')))
                ->validationMessages(['required' => '¿Cuántas trae?'])
                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                ->disabled(fn (Get $get): bool => blank($get('base')));
            $campos[] = Toggle::make('controla_existencia')
                ->hiddenLabel()
                ->default(fn (): bool => Negocio::actual()->controlaExistenciaPorDefecto());
        }

        $campos[] = Toggle::make('activo')
            ->hiddenLabel()
            ->default(true);

        return $campos;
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
        $tasaGeneral = number_format((float) config('honduras.impuestos.isv.tasa_general'), 4, '.', '');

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
                    'tasa_isv'     => $tasaGeneral,
                    // El default lo decide el tipo de negocio: la cafetería no
                    // lleva existencias (C1), la abarrotería sí.
                    'controla_existencia' => Negocio::actual()->controlaExistenciaPorDefecto(),
                    'activo'              => true,
                ]),
                'clave'   => $clave,
                'nombre'  => $combinacion['nombre'],
                'valores' => $combinacion['valores'],
                'nueva'   => ! isset($porClave[$clave]),
            ];
        }

        $set('matriz', self::engancharNuevasALaPrincipal($filas));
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

        foreach ($variantes as $variante) {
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
                'costo'               => $variante->costo,
                'tasa_isv'            => $variante->tasa_isv,
                'controla_existencia' => $variante->controla_existencia,
                'activo'              => $variante->activo,
            ];
        }

        return $filas;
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
        $variantes = $producto->variantes()->with(['valores', 'codigoPrincipal', 'base'])->get();

        $data['matriz'] = self::matrizDesde(...$variantes->all());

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
