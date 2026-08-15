<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Schemas;

use App\Models\Atributo;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Variante;
use App\Services\Catalogo\GenerarVariantesService;
use App\Services\Catalogo\GuardarImagenesService;
use App\Support\ImageOptimizer;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Formulario de producto — el más complejo del panel (§10.7).
 *
 * El requisito duro: la dueña debe VER las variantes que se van a crear antes
 * de crearlas, con precio y SKU editables por fila, y poder descartar las
 * combinaciones que su tienda no maneja.
 *
 * Mecanismo elegido: botón explícito "Generar matriz" en vez de recalcular en
 * cada clic. La reactividad por checkbox en Livewire es frágil y opaca; el
 * flujo marcar → generar → revisar → guardar es más legible para quien carga
 * un menú de 40 productos por primera vez.
 *
 * `valores` y `matriz` NO son columnas de `productos`: van con
 * dehydrated(false) y los persiste la Page llamando a GenerarVariantesService,
 * que es la única puerta que escribe variantes (§11).
 */
class ProductoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('producto')
                ->persistTabInQueryString()
                ->columnSpanFull()
                ->tabs([
                    self::tabIdentificacion(),
                    self::tabVariantes(),
                    self::tabMenu(),
                    self::tabEstado(),
                ]),
        ]);
    }

    private static function tabIdentificacion(): Tab
    {
        return Tab::make('Identificación')
            ->icon('heroicon-o-identification')
            ->schema([
                Section::make('Datos del producto')
                    ->description('Lo que la clienta ve en el menú y en el ticket.')
                    ->icon('heroicon-o-cube')
                    ->aside()
                    ->schema([
                        TextInput::make('nombre')
                            ->label('Nombre')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (Set $set, ?string $state, string $operation): void {
                                // El slug es la URL pública del menú: si cambia
                                // después de compartirlo, el enlace muere.
                                if ($operation === 'create' && filled($state)) {
                                    $set('slug', Str::slug($state));
                                }
                            })
                            ->placeholder('Ej: Latte'),
                        TextInput::make('slug')
                            ->label('Identificador en la URL')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true)
                            ->helperText('Se usa en el enlace del menú público. Cambiarlo rompe los enlaces ya compartidos.'),
                        Textarea::make('descripcion')
                            ->label('Descripción')
                            ->rows(3)
                            ->maxLength(1000)
                            ->helperText('Visible en el menú público. No escribir aquí datos internos ni costos.')
                            ->placeholder('Espresso doble con leche vaporizada.'),
                    ]),

                Section::make('Clasificación')
                    ->description('El tipo define qué tamaños y qué extras aplican. La categoría ordena el menú.')
                    ->icon('heroicon-o-tag')
                    ->aside()
                    ->schema([
                        Select::make('tipo_producto_id')
                            ->label('Tipo de producto')
                            ->relationship('tipoProducto', 'nombre')
                            ->required()
                            ->preload()
                            ->searchable()
                            ->live()
                            // Cambiar el tipo después de tener variantes las
                            // dejaría apuntando a atributos de otro tipo. Es la
                            // misma lógica de §10.3 con los campos del código.
                            ->disabledOn('edit')
                            ->helperText(fn (string $operation): string => $operation === 'edit'
                                ? 'No se puede cambiar: las variantes ya creadas dependen de los atributos de este tipo.'
                                : 'Bebida caliente, Repostería, Empacado…'),
                        Select::make('categoria_id')
                            ->label('Categoría')
                            ->relationship('categoria', 'nombre')
                            ->required()
                            ->preload()
                            ->searchable(),
                        Select::make('marca_id')
                            ->label('Marca')
                            ->relationship('marca', 'nombre')
                            ->preload()
                            ->searchable()
                            ->helperText('Opcional. Una cafetería casi no la usa.'),
                        Select::make('unidad_id')
                            ->label('Unidad')
                            ->relationship('unidad', 'nombre')
                            ->required()
                            ->preload(),
                    ]),
            ]);
    }

    private static function tabVariantes(): Tab
    {
        return Tab::make('Variantes y precios')
            ->icon('heroicon-o-squares-2x2')
            ->schema([
                Section::make('Combinaciones que maneja la tienda')
                    ->description('Marcá los valores que vendés. Después presioná "Generar matriz" para ver las variantes antes de crearlas.')
                    ->icon('heroicon-o-adjustments-horizontal')
                    ->schema([
                        Grid::make(3)
                            ->schema(fn (Get $get): array => self::checkboxesDeAtributos($get('tipo_producto_id')))
                            ->key('checkboxes-atributos'),
                    ])
                    ->footerActions([
                        Action::make('generarMatriz')
                            ->label('Generar matriz de variantes')
                            ->icon('heroicon-o-sparkles')
                            ->color('primary')
                            ->action(function (Get $get, Set $set): void {
                                self::recalcularMatriz($get, $set);
                            }),
                    ]),

                Section::make('Matriz de variantes')
                    ->description('Una fila por combinación. El precio incluye ISV. Borrá las filas que tu tienda no maneja.')
                    ->icon('heroicon-o-table-cells')
                    ->schema([
                        Repeater::make('matriz')
                            ->label('')
                            ->dehydrated(false)
                            ->addable(false)
                            ->reorderable(false)
                            ->deletable()
                            ->deleteAction(fn ($action) => $action->requiresConfirmation()
                                ->modalHeading('Descartar esta combinación')
                                ->modalDescription('La variante se desactiva, no se borra: si ya tuvo ventas, el histórico tiene que seguir cuadrando.'))
                            ->table([
                                TableColumn::make('Combinación')->width('20%'),
                                TableColumn::make('SKU')->width('18%'),
                                TableColumn::make('Precio (con ISV)')->width('15%'),
                                TableColumn::make('Costo')->width('15%'),
                                TableColumn::make('ISV')->width('12%'),
                                TableColumn::make('Lleva inventario')->width('10%'),
                                TableColumn::make('Activa')->width('10%'),
                            ])
                            ->schema([
                                TextInput::make('nombre')
                                    ->disabled()
                                    ->placeholder('Única'),
                                TextInput::make('sku')
                                    ->maxLength(255)
                                    ->placeholder('Automático'),
                                TextInput::make('precio_venta')
                                    ->numeric()
                                    ->required()
                                    ->minValue(0)
                                    ->step('0.01')
                                    ->prefix('L'),
                                TextInput::make('costo')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step('0.0001')
                                    ->prefix('L')
                                    ->default('0'),
                                Select::make('tasa_isv')
                                    ->options([
                                        '0.1500' => '15%',
                                        '0.1800' => '18%',
                                        '0.0000' => 'Exento',
                                    ])
                                    ->required()
                                    ->default('0.1500'),
                                Toggle::make('controla_existencia')
                                    ->inline(false)
                                    ->default(false),
                                Toggle::make('activo')
                                    ->inline(false)
                                    ->default(true),
                            ]),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
            ]);
    }

    private static function tabMenu(): Tab
    {
        return Tab::make('Menú y fotos')
            ->icon('heroicon-o-photo')
            ->schema([
                Section::make('Vitrina pública')
                    ->description('Lo que se publica en el enlace del menú. Nunca se expone costo ni existencia.')
                    ->icon('heroicon-o-globe-alt')
                    ->aside()
                    ->schema([
                        Toggle::make('publicar_en_catalogo')
                            ->label('Publicar en el menú')
                            ->onColor('success')
                            ->helperText('El valor inicial lo decide la configuración de la tienda.'),
                        TextInput::make('orden_menu')
                            ->label('Orden en el menú')
                            ->numeric()
                            ->default(0)
                            ->minValue(0)
                            ->helperText('Menor número, más arriba.'),
                    ]),

                Section::make('Fotos')
                    ->description('Una cafetería sin fotos no tiene menú, tiene una lista de precios.')
                    ->icon('heroicon-o-camera')
                    ->aside()
                    ->schema([
                        FileUpload::make('fotos')
                            ->label('')
                            ->image()
                            ->multiple()
                            ->reorderable()
                            ->imageEditor()
                            ->directory('productos')
                            ->maxSize(4096)
                            ->maxFiles(6)
                            // dehydrated(false): `fotos` no es columna de
                            // productos. Las persiste GuardarImagenesService
                            // desde la Page, en la tabla `imagenes`.
                            ->dehydrated(false)
                            /*
                             * §9.G.7: la clienta abre el menú con datos
                             * móviles, no con fibra. Se reduce a 1200 px de
                             * ancho ANTES de subir y se guarda en WebP, que
                             * pesa 25-35% menos sin pérdida visible.
                             */
                            ->imageResizeMode('contain')
                            ->imageResizeTargetWidth('1200')
                            ->imageResizeUpscale(false)
                            ->saveUploadedFileUsing(
                                // maxWidth en el servidor: el resize del
                                // navegador de arriba es una optimización, no
                                // una garantía. Esta línea sí lo es.
                                fn (TemporaryUploadedFile $file): string => ImageOptimizer::toWebp(
                                    file: $file,
                                    directory: 'productos',
                                    quality: 82,
                                    maxWidth: 1200,
                                )
                            )
                            ->helperText('Hasta 6 imágenes, 4 MB cada una. Se convierten a WebP automáticamente. La primera es la que sale en la tarjeta del menú.'),
                    ]),
            ]);
    }

    private static function tabEstado(): Tab
    {
        return Tab::make('Estado')
            ->icon('heroicon-o-power')
            ->schema([
                Section::make('Disponibilidad')
                    ->icon('heroicon-o-power')
                    ->aside()
                    ->schema([
                        Toggle::make('activo')
                            ->label('Producto activo')
                            ->default(true)
                            ->onColor('success')
                            ->offColor('danger')
                            ->helperText('Un producto inactivo desaparece de la pantalla de venta y del menú público, pero conserva su histórico.'),
                    ]),
            ]);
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

        return $tipo->atributosDeVariante
            ->map(fn (Atributo $atributo): CheckboxList => CheckboxList::make("valores.{$atributo->id}")
                ->label($atributo->nombre)
                ->options($atributo->valores->pluck('valor', 'id')->all())
                ->bulkToggleable()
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
                    'sku'                 => null,
                    'precio_venta'        => null,
                    'costo'               => '0',
                    'tasa_isv'            => $tasaGeneral,
                    'controla_existencia' => false,
                    'activo'              => true,
                ]),
                'clave'   => $clave,
                'nombre'  => $combinacion['nombre'],
                'valores' => $combinacion['valores'],
            ];
        }

        $set('matriz', $filas);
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
                'clave'               => $variante->clave_atributos,
                'nombre'              => $variante->nombre_variante,
                'valores'             => $variante->valores->pluck('id')->all(),
                'sku'                 => $variante->sku,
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
        $variantes = $producto->variantes()->with('valores')->get();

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
