<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Schemas;

use App\Domain\Inventario\CostoDeEntrada;
use App\Domain\ValueObjects\CodigoBarras;
use App\Enums\EstadoEntrada;
use App\Models\CodigoBarra;
use App\Models\Entrada;
use App\Models\EntradaLinea;
use App\Models\Existencia;
use App\Models\Proveedor;
use App\Models\Tienda;
use App\Models\Unidad;
use App\Models\Variante;
use App\Support\BuscarPorPalabras;
use App\Support\Cantidad;
use App\Support\CostoConIsv;
use App\Support\Dinero;
use App\Support\Mayusculas;
use App\Support\Negocio;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\VerticalAlignment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * Lo que llegó en el camión (13-oct-2026; rediseño 14-oct-2026).
 *
 * Se carga en la presentación en que vino: 10 FARDOS a L 300.00, no 240 Cocas
 * a L 12.50. Es lo que dice la factura del proveedor, y la conversión la hace
 * el kardex.
 *
 * ── Cómo se carga ────────────────────────────────────────────────────────
 * Arriba de la tabla hay un buscador que manda el lector: cada escaneo agrega
 * la línea (o le suma uno si ya estaba) y deja el foco listo para el
 * siguiente, igual que la caja. El costo se llena con el de la última compra
 * de esa misma presentación: casi siempre es el mismo, y si cambió, la dueña
 * lo corrige encima.
 *
 * Cada línea dice cuánto hay, a cuánto sale cada libra de esta compra y a
 * cuánto queda el costo promedio. Solo COSTO (5-dic-2026): el precio de venta
 * depende de la ganancia de cada presentación y se ve en Productos y en
 * Existencias. Al registrar, lo que tiene ganancia % actualiza su precio solo.
 *
 * ── Como viene en la factura (10-dic-2026) ───────────────────────────────
 * El costo de cada uno con su ISV (si el negocio escribe así los costos), el
 * descuento de la línea en lempiras, el flete de la factura y el total que
 * dice el papel. Lo que se ve son lempiras de la factura; lo que entra al
 * kardex lo calcula `CostoDeEntrada`, la misma cuenta que usa el registro.
 */
class EntradaForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Factura del proveedor')
                ->icon('heroicon-o-truck')
                ->columns(['default' => 1, 'md' => 3])
                ->columnSpanFull()
                ->schema([
                    DatePicker::make('fecha_operacion')
                        ->label('Fecha')
                        ->required()
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->default(fn (): string => Carbon::today()->toDateString())
                        // endOfDay y no today(): el selector guarda la fecha CON la hora en
                        // que se abrió la página ("2026-10-14 00:28:39"), y contra
                        // las 00:00:00 de hoy la regla rechazaba la fecha de hoy
                        // (§9.H #32).
                        ->maxDate(fn (): string => Carbon::today()->endOfDay()->toDateTimeString())
                        ->hintIcon('heroicon-o-information-circle', tooltip: 'La de la factura del proveedor. Puede ser de ayer.'),

                    /*
                     * Del catálogo de proveedores (3-dic-2026): con texto
                     * suelto, "Distribuidora Occidente" y "distribuidora
                     * occidente" eran dos y el historial de compras no sumaba.
                     * El que llega por primera vez se crea desde acá mismo.
                     */
                    Select::make('proveedor_id')
                        ->label('Proveedor')
                        // La cajera registra entradas pero no crea proveedores (5-dic-2026).
                        ->placeholder(fn (): string => Auth::user()?->can('Create:Proveedor') === true
                            ? 'Buscá o creá el proveedor'
                            : 'Buscá el proveedor')
                        ->searchable()
                        ->preload()
                        ->options(fn (): array => Proveedor::query()->activos()->orderBy('nombre')->limit(200)->pluck('nombre', 'id')->all())
                        ->getSearchResultsUsing(fn (string $search): array => Proveedor::query()
                            ->activos()
                            ->where('nombre', 'ilike', '%'.addcslashes($search, '\\%_').'%')
                            ->orderBy('nombre')
                            ->limit(30)
                            ->pluck('nombre', 'id')
                            ->all())
                        ->getOptionLabelUsing(fn (mixed $value): ?string => Proveedor::query()->whereKey($value)->value('nombre'))
                        ->createOptionForm([
                            TextInput::make('nombre')
                                ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
                                ->label('Nombre del proveedor')
                                ->required()
                                ->maxLength(150)
                                ->placeholder('Ej: Distribuidora del Norte'),
                            TextInput::make('telefono')
                                ->label('Teléfono')
                                ->tel()
                                ->maxLength(20),
                        ])
                        ->createOptionUsing(function (array $data): int {
                            $proveedor = Proveedor::delNombre((string) $data['nombre']);

                            if (filled($data['telefono'] ?? null) && $proveedor->telefono === null) {
                                $proveedor->update(['telefono' => (string) $data['telefono']]);
                            }

                            return $proveedor->id;
                        })
                        ->createOptionAction(fn (Action $action): Action => $action
                            ->modalHeading('Proveedor nuevo')
                            ->modalWidth('md')
                            ->visible(fn (): bool => Auth::user()?->can('Create:Proveedor') === true)),

                    TextInput::make('documento_proveedor')
                        ->label('Factura del proveedor')
                        ->maxLength(60)
                        ->placeholder('000-001-01-00012345'),

                    /*
                     * 10-dic-2026: "el total de la factura para cuadrar". Se
                     * compara con la suma de lo cargado, abajo de la tabla.
                     */
                    TextInput::make('total_factura')
                        ->label('Total de la factura')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('L')
                        ->placeholder('Opcional: para ver si cuadra')
                        ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                        ->live(onBlur: true),

                    TextInput::make('flete')
                        ->label('Flete')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('L')
                        ->placeholder('0.00')
                        ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                        ->hintIcon('heroicon-o-information-circle', tooltip: 'Lo que costó traerla. Se reparte en el costo de cada línea según lo que vale.')
                        ->live(onBlur: true),

                    // Una línea y no un cuadro de texto: casi nunca se usa, y
                    // cuando se usa es "faltó un fardo".
                    TextInput::make('notas')
                        ->label('Notas')
                        ->maxLength(1000)
                        ->placeholder('Opcional'),
                ]),

            Section::make('Lo que llegó')
                ->icon('heroicon-o-cube')
                ->description(fn (): string => Negocio::actual()->costoConIsv()
                    ? 'El costo de cada uno como viene en la factura: con ISV si es gravado; si es exento, el costo. El descuento, en lempiras.'
                    : 'Costo sin ISV si recuperás crédito fiscal; si no, con ISV. El descuento, en lempiras.')
                ->columnSpanFull()
                ->schema([
                    View::make('filament.resources.entradas.escaner'),

                    Repeater::make('lineas')
                        ->hiddenLabel()
                        ->required()
                        ->minItems(1)
                        ->defaultItems(0)
                        ->validationMessages(['required' => 'Escaneá o agregá al menos un producto.', 'min' => 'Escaneá o agregá al menos un producto.'])
                        ->addActionLabel('Agregar a mano')
                        ->reorderable(false)
                        ->table([
                            TableColumn::make('Producto')->alignment(Alignment::Start)->markAsRequired()->verticalAlignment(VerticalAlignment::Start),
                            TableColumn::make('Cantidad')->width('7rem')->alignment(Alignment::End)->markAsRequired()->verticalAlignment(VerticalAlignment::Start),
                            TableColumn::make('Costo c/u')->width('9.5rem')->alignment(Alignment::End)->markAsRequired()->verticalAlignment(VerticalAlignment::Start),
                            TableColumn::make('Descuento')->width('8rem')->alignment(Alignment::End)->verticalAlignment(VerticalAlignment::Start),
                            TableColumn::make('Importe')->width('15rem')->alignment(Alignment::End)->verticalAlignment(VerticalAlignment::Start),
                        ])
                        ->schema([
                            /*
                             * Producto, y debajo —solo si controla vencimiento
                             * (4-dic-2026)— la fecha y el lote. En la misma
                             * celda: una columna más deja sin espacio el nombre.
                             */
                            Group::make([
                                Select::make('variante_id')
                                    ->hiddenLabel()
                                    ->required()
                                    ->distinct()
                                    ->validationMessages(['distinct' => 'Ya está en otra línea: sumá la cantidad ahí.'])
                                    ->searchable()
                                    ->getSearchResultsUsing(fn (string $search): array => self::buscar($search, conSurtidas: false))
                                    ->getOptionLabelUsing(fn (mixed $value): ?string => is_numeric($value) ? self::etiquetaDe((int) $value) : null)
                                    ->placeholder('Nombre o código de barras')
                                    ->helperText(fn (Get $get): ?HtmlString => is_numeric($get('variante_id'))
                                        ? self::ayudaDeProducto((int) $get('variante_id'))
                                        : null)
                                    // live: al elegir el quintal, la celda del subtotal ya
                                    // dice cuántas libras entran, y el costo se llena.
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                        if (is_numeric($state) && blank($get('costo_unitario'))) {
                                            $set('costo_unitario', self::ultimoCosto((int) $state));
                                        }
                                    }),
                                Grid::make(2)
                                    ->visible(fn (Get $get): bool => self::controlaVencimiento($get('variante_id')))
                                    ->schema([
                                        DatePicker::make('vence')
                                            ->label('Vence')
                                            ->prefix('Vence')
                                            ->minDate(fn (): string => Carbon::today()->toDateString())
                                            ->required()
                                            ->validationMessages([
                                                'required'       => 'Este producto controla vencimiento: poné la fecha.',
                                                'after_or_equal' => 'Ya está vencido: no puede entrar.',
                                            ]),
                                        TextInput::make('lote')
                                            ->label('Lote')
                                            ->placeholder('Lote (opcional)')
                                            ->maxLength(40),
                                    ]),
                            ]),
                            TextInput::make('cantidad')
                                ->required()
                                ->numeric()
                                ->minValue(0.001)
                                ->default('1')
                                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                                ->live(onBlur: true),
                            TextInput::make('costo_unitario')
                                ->required()
                                ->numeric()
                                ->minValue(0)
                                ->placeholder('0.00')
                                ->prefix('L')
                                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                                ->live(onBlur: true),
                            // En lempiras, como viene impreso: «Ahorro L 260.00».
                            TextInput::make('descuento')
                                ->numeric()
                                ->minValue(0)
                                ->placeholder('0.00')
                                ->extraInputAttributes(['class' => 'text-right tabular-nums'])
                                ->rule(fn (Get $get): Closure => self::reglaDeDescuento($get))
                                ->live(onBlur: true),
                            TextEntry::make('subtotal')
                                ->hiddenLabel()
                                ->html()
                                ->state(fn (Get $get, Component $component): HtmlString => self::celdaDeSubtotal(
                                    $get,
                                    self::claveDeLinea($component),
                                )),
                        ]),

                    TextEntry::make('total_estimado')
                        ->hiddenLabel()
                        ->html()
                        ->columnSpanFull()
                        ->state(fn (Get $get): HtmlString => self::filaDeTotal($get)),

                    // Que no cuadre no frena: se cargó lo identificado y lo
                    // demás queda pendiente. Pero se dice, y se confirma.
                    Checkbox::make('registrar_con_diferencia')
                        ->label(fn (Get $get): string => 'Registrar igual: '.mb_lcfirst(self::textoDeDiferencia($get) ?? ''))
                        ->accepted()
                        ->validationMessages(['accepted' => 'La factura no cuadra con lo cargado: marcá esto para registrar igual.'])
                        ->dehydrated(false)
                        ->visible(fn (Get $get): bool => self::textoDeDiferencia($get) !== null)
                        ->columnSpanFull(),

                    /*
                     * 5-dic-2026, DECISIÓN de Mauricio: "el precio de venta se
                     * recalcula en automático si es por porcentaje; si no, el
                     * usuario lo cambia a mano. Más fácil y nos complicamos
                     * menos". Ya no hay interruptor: lo dice y lo hace.
                     */
                    Text::make('Al registrar, los productos con ganancia % actualizan su precio solos. Los demás se cambian a mano.')
                        ->color('gray')
                        ->columnSpanFull(),
                ]),
        ]);
    }

    // ── Buscar ────────────────────────────────────────────────────────────

    /**
     * Productos por código de barras exacto primero (el lector) y por nombre
     * después — el mismo orden que la caja (§9.F10). Por nombre, cada palabra
     * en cualquier orden, sin tildes y sin plural: «frijoles quintal»
     * encuentra «Frijol rojo · Quintal».
     *
     * @return array<int, string>
     */
    public static function buscar(string $texto, int $limite = 20, bool $conSurtidas = true): array
    {
        $texto = trim($texto);

        if ($texto === '') {
            return [];
        }

        $porCodigo = self::porCodigo($texto);

        $ids = Variante::query()
            ->select('variantes.id')
            ->join('productos', 'productos.id', '=', 'variantes.producto_id')
            ->where('variantes.activo', true)
            // 14-dic-2026: solo como se compra. La coca de 3 litros que llega
            // en fardo de 6 sale solo como FARDO; la existencia igual se
            // cuenta en unidades.
            // Sin ninguna marcada para comprar, entra la unidad.
            ->where(fn ($q) => $q->where('variantes.se_compra', true)
                ->orWhere(fn ($unidad) => $unidad->whereNull('variantes.variante_base_id')
                    ->whereNotExists(fn ($otra) => $otra->selectRaw('1')
                        ->from('variantes as comprada')
                        ->whereColumn('comprada.producto_id', 'variantes.producto_id')
                        ->where('comprada.se_compra', true)
                        ->where('comprada.activo', true))))
            ->whereNull('productos.deleted_at')
            // La caja surtida se abre con el escáner de arriba; en la línea
            // a mano no, porque no tiene existencia propia (6-dic-2026).
            ->when(! $conSurtidas, fn ($q) => $q->whereDoesntHave('componentes'))
            ->where(function ($q) use ($texto, $porCodigo): void {
                // «frijoles», «jabon», «quintal frijol»: ver BuscarPorPalabras.
                $q->where(function ($todas) use ($texto): void {
                    BuscarPorPalabras::aplicar($todas, ['productos.nombre', 'variantes.nombre_variante', 'variantes.sku'], $texto);
                });

                if ($porCodigo !== null) {
                    $q->orWhere('variantes.id', $porCodigo);
                }
            })
            ->orderBy('productos.nombre')
            ->orderBy('variantes.factor_base')
            ->limit($limite)
            ->pluck('variantes.id');

        // Una consulta para todas, no una por opción (§4.L4).
        $variantes = Variante::query()
            ->with(['producto:id,nombre,unidad_id', 'producto.unidad:id,nombre,abreviatura', 'base:id,controla_existencia'])
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        $opciones = [];

        foreach ($ids as $id) {
            $variante = $variantes->get((int) $id);

            if ($variante instanceof Variante) {
                $opciones[(int) $id] = self::etiquetaPara($variante);
            }
        }

        return $opciones;
    }

    /**
     * La variante activa que tiene exactamente este código, si alguna.
     * Normalizado igual que al guardar (§9.F3): el UPC-A de 12 se encuentra.
     *
     * Cualquier código, no solo los de 8 a 14 dígitos (5-dic-2026): un
     * CODE128 con letras como «sci150» se vendía en la caja pero en Entradas
     * decía "Nada coincide". Es una búsqueda exacta por el índice único, igual
     * que la caja: no cuesta nada probarla antes que el nombre.
     */
    public static function porCodigo(string $texto): ?int
    {
        $codigo = CodigoBarras::normalizar($texto);

        if ($codigo === '') {
            return null;
        }

        $id = CodigoBarra::query()
            ->where('codigo', $codigo)
            ->whereHas('variante', fn ($q) => $q->where('activo', true))
            ->value('variante_id');

        return is_numeric($id) ? (int) $id : null;
    }

    // ── Lo que se ve de cada línea ───────────────────────────────────────

    /**
     * "Frijol rojo · Quintal de 100 libras". Lo que trae la presentación,
     * dicho con palabras: así nadie carga 100 quintales creyendo que eran 100
     * libras. (Antes decía "(×100)" y en el mostrador no se entendía.)
     */
    public static function etiquetaDe(int $varianteId): ?string
    {
        $variante = self::cargar($varianteId);

        return $variante instanceof Variante ? self::etiquetaPara($variante) : null;
    }

    public static function etiquetaPara(Variante $variante): string
    {
        $nombre = $variante->producto->nombre;
        $presentacion = trim((string) $variante->nombre_variante);
        $contenido = $variante->contenidoEnTexto();

        if ($presentacion !== '') {
            $nombre .= ' · '.$presentacion.($contenido !== null ? ' de '.$contenido : '');
        }

        if (! $variante->varianteDeExistencia()->controla_existencia) {
            $nombre .= $variante->esSurtida() ? ' — caja surtida: se abre en lo que trae' : ' — no lleva inventario';
        }

        return $nombre;
    }

    /**
     * Debajo del producto: cuánto hay y a cuánto está el costo hoy.
     *
     * 5-dic-2026: "solo el costo, no el de venta: se compra y muestra el
     * ponderado; se vende por libra y cada presentación tiene su margen".
     * La entrada es de COMPRA: el precio de venta se ve y se decide en
     * Productos y en Existencias, no acá.
     */
    public static function ayudaDeProducto(int $varianteId): ?HtmlString
    {
        $variante = self::cargar($varianteId);

        if (! $variante instanceof Variante) {
            return null;
        }

        $unidad = $variante->producto->unidad;
        $hoy = self::existenciaDe($variante);

        if ($hoy === null || ! $unidad instanceof Unidad) {
            return null;
        }

        $texto = 'Stock '.self::corta($unidad, $hoy['cantidad']);

        if (Dinero::comparar($hoy['costo'], '0') > 0) {
            $texto .= ' · Costo prom. '.Dinero::formatear(self::comoEnFactura($variante, $hoy['costo'])).'/'.self::abreviatura($unidad);
        }

        return new HtmlString(e($texto));
    }

    /**
     * "44 lb", "240 u": la cantidad con la abreviatura de su unidad.
     */
    private static function corta(Unidad $unidad, mixed $cantidad): string
    {
        return Cantidad::formatear($cantidad).' '.self::abreviatura($unidad);
    }

    private static function abreviatura(Unidad $unidad): string
    {
        $abreviatura = trim((string) $unidad->abreviatura);

        return $abreviatura !== '' ? $abreviatura : mb_strtolower($unidad->nombre);
    }

    /**
     * El costo de la última compra de esta MISMA presentación, como se
     * escribió de la factura, sin contar las entradas anuladas. Null si
     * nunca se compró. Las de antes del 10-dic-2026 no guardaban el de la
     * factura: ahí vale el que se escribió entonces.
     */
    public static function ultimoCosto(int $varianteId): ?string
    {
        $linea = EntradaLinea::query()
            ->join('entradas', 'entradas.id', '=', 'entrada_lineas.entrada_id')
            ->where('entrada_lineas.variante_id', $varianteId)
            ->where('entradas.estado', '!=', EstadoEntrada::Anulada->value)
            ->orderByDesc('entradas.fecha_operacion')
            ->orderByDesc('entradas.id')
            ->first(['entrada_lineas.costo_factura', 'entrada_lineas.costo_unitario']);

        if (! $linea instanceof EntradaLinea) {
            return null;
        }

        return Dinero::redondear($linea->costo_factura ?? $linea->costo_unitario, 2);
    }

    /**
     * Un costo del inventario (sin ISV) como se escribe en la factura: con
     * el ISV de la presentación si el negocio escribe así los costos. Para
     * llenar la línea con el promedio de lo que ya hay.
     */
    public static function comoEnFactura(Variante|int $variante, mixed $costoSinIsv): string
    {
        $variante = $variante instanceof Variante ? $variante : self::cargar($variante);

        return CostoConIsv::paraMostrar($costoSinIsv, $variante instanceof Variante ? $variante->tasa_isv : '0');
    }

    /**
     * El importe de la línea (cantidad × costo − descuento) y, debajo, el
     * costo: lo que cuesta cada libra de esta compra —con su parte del
     * flete— y a cuánto queda el promedio ponderado con lo que ya había
     * (§8.3 #7): «L 18.00/lb → prom. L 16.47/lb». Ver la libra antes de
     * guardar ataja el error de dedo en el costo del quintal.
     *
     * Todo en lempiras de la factura: con ISV si así se escriben los costos.
     */
    private static function celdaDeSubtotal(Get $get, ?string $clave): HtmlString
    {
        $calculo = self::calculoDe((array) ($get('../../lineas') ?? []), $get('../../flete'));
        $linea = $clave !== null ? ($calculo['lineas'][$clave] ?? null) : null;
        $importe = $linea['importe'] ?? CostoDeEntrada::importe($get('cantidad') ?? 0, $get('costo_unitario') ?? 0, $get('descuento') ?? 0);
        $variante = is_numeric($get('variante_id')) ? self::cargar((int) $get('variante_id')) : null;

        $html = '<div class="w-full space-y-1 text-right leading-tight">'
            .'<div class="text-base font-semibold tabular-nums">'.e(Dinero::formatear($importe)).'</div>';

        $detalle = $variante instanceof Variante ? self::detalleDeCosto($variante, $get('cantidad'), $linea) : null;

        if ($detalle !== null) {
            $html .= '<div class="whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">'.e($detalle).'</div>';
        }

        return new HtmlString($html.'</div>');
    }

    /**
     * «+ flete L 35.92 · L 18.00/lb → prom. L 16.47/lb», «L 12.50/u»,
     * «→ prom. L 45.00/u» o «sin inventario». Null si no hay nada que
     * agregar al importe.
     *
     * @param array{importe: string, flete: string, costo_unitario: string, subtotal: string}|null $linea
     */
    private static function detalleDeCosto(Variante $variante, mixed $cantidad, ?array $linea): ?string
    {
        if (! $variante->varianteDeExistencia()->controla_existencia) {
            return 'sin inventario';
        }

        $unidad = $variante->producto->unidad;

        if (! $unidad instanceof Unidad || $linea === null || Dinero::comparar($linea['costo_unitario'], '0') <= 0) {
            return null;
        }

        $abreviatura = self::abreviatura($unidad);
        $factor = $variante->variante_base_id !== null ? $variante->factor_base : '1';
        $porUnidad = Dinero::dividir($linea['costo_unitario'], $factor);
        $entran = Dinero::multiplicar(Dinero::comparar($cantidad ?? 0, '0') > 0 ? $cantidad : '0', $factor);
        $promedio = self::costoDespuesDeEntrar($variante->varianteDeExistencia(), $entran, $porUnidad);

        $partes = [];

        // De un empaque se dice lo que sale cada libra: el costo del quintal
        // no se compara de un vistazo con el de la libra. Con flete, siempre:
        // el costo ya no es el de la factura.
        if ($variante->variante_base_id !== null || Dinero::comparar($linea['flete'], '0') > 0) {
            $partes[] = Dinero::formatear(self::comoEnFactura($variante, $porUnidad)).'/'.$abreviatura;
        }

        if (Dinero::redondear($promedio) !== Dinero::redondear($porUnidad)) {
            $partes[] = 'prom. '.Dinero::formatear(self::comoEnFactura($variante, $promedio)).'/'.$abreviatura;
        }

        $texto = implode(' → ', $partes);

        if (Dinero::comparar($linea['flete'], '0') > 0) {
            $texto = '+ flete '.Dinero::formatear($linea['flete']).($texto !== '' ? ' · '.$texto : '');
        }

        return $texto === '' ? null : $texto;
    }

    /**
     * La cuenta de toda la tabla, por clave de línea: la misma que hace el
     * registro (`CostoDeEntrada`). Las líneas sin producto cuentan con ISV
     * cero y cantidad cero.
     *
     * @param array<int|string, mixed> $lineas
     *
     * @return array{lineas: array<string, array{importe: string, flete: string, costo_unitario: string, subtotal: string}>, importe: string}
     */
    public static function calculoDe(array $lineas, mixed $flete): array
    {
        $claves = [];
        $datos = [];

        foreach ($lineas as $clave => $linea) {
            if (! is_array($linea)) {
                continue;
            }

            $variante = is_numeric($linea['variante_id'] ?? null) ? self::cargar((int) $linea['variante_id']) : null;
            $claves[] = (string) $clave;
            $datos[] = [
                'cantidad'  => is_numeric($linea['cantidad'] ?? null) ? (string) $linea['cantidad'] : '0',
                'costo'     => is_numeric($linea['costo_unitario'] ?? null) ? (string) $linea['costo_unitario'] : '0',
                'descuento' => is_numeric($linea['descuento'] ?? null) ? (string) $linea['descuento'] : '0',
                'tasa'      => $variante instanceof Variante ? (string) $variante->tasa_isv : '0',
            ];
        }

        $calculo = CostoDeEntrada::calcular($datos, is_numeric($flete) ? (string) $flete : '0', Negocio::actual()->costoConIsv());

        return [
            'lineas'  => array_combine($claves, $calculo['lineas']),
            'importe' => $calculo['importe'],
        ];
    }

    /**
     * La clave de la línea del repetidor en que está la celda: el último
     * pedazo de la ruta de su estado («data.lineas.{clave}»).
     */
    private static function claveDeLinea(Component $component): ?string
    {
        $ruta = $component->getContainer()->getStatePath();

        return $ruta !== '' ? (string) str($ruta)->afterLast('.') : null;
    }

    /**
     * El descuento no pasa de lo que vale la línea.
     */
    private static function reglaDeDescuento(Get $get): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail) use ($get): void {
            if (! is_numeric($value)) {
                return;
            }

            $bruto = Dinero::redondear(Dinero::multiplicar($get('cantidad') ?? 0, $get('costo_unitario') ?? 0));

            if (Dinero::comparar($value, $bruto) > 0) {
                $fail('El descuento pasa de lo que vale la línea ('.Dinero::formatear($bruto).').');
            }
        };
    }

    /**
     * «Faltan L 3,919.55 por cargar» o «Cargaste L 12.00 de más». Null si no
     * se escribió el total de la factura o si cuadra.
     */
    public static function textoDeDiferencia(Get $get): ?string
    {
        $factura = $get('total_factura');

        if (! is_numeric($factura)) {
            return null;
        }

        $cargado = self::calculoDe((array) ($get('lineas') ?? []), $get('flete'))['importe'];
        $diferencia = Dinero::redondear(Dinero::restar($factura, $cargado));

        return match (Dinero::comparar($diferencia, '0')) {
            0       => null,
            1       => 'Faltan '.Dinero::formatear($diferencia).' por cargar',
            default => 'Cargaste '.Dinero::formatear(Dinero::restar('0', $diferencia)).' de más',
        };
    }

    /**
     * El costo promedio ponderado que deja esta entrada (§8.3 #7): lo que hay
     * a su costo más lo que entra a su costo. Sin existencia previa, el costo
     * de esta compra.
     */
    private static function costoDespuesDeEntrar(Variante $base, string $entran, string $costoUnidad): string
    {
        if (! $base->controla_existencia || Dinero::comparar($entran, '0') <= 0) {
            return $costoUnidad;
        }

        $tiendaId = Tienda::query()->activas()->orderBy('id')->value('id');
        $fila = is_numeric($tiendaId)
            ? Existencia::query()->where('tienda_id', $tiendaId)->where('variante_id', $base->id)->first(['cantidad', 'costo_promedio'])
            : null;

        if (! $fila instanceof Existencia || Dinero::comparar($fila->cantidad, '0') <= 0 || Dinero::comparar($fila->costo_promedio, '0') <= 0) {
            return $costoUnidad;
        }

        $valor = Dinero::sumar(Dinero::multiplicar($fila->cantidad, $fila->costo_promedio), Dinero::multiplicar($entran, $costoUnidad));

        return Dinero::dividir($valor, Dinero::sumar($fila->cantidad, $entran));
    }

    /**
     * Abajo de la tabla: lo cargado, el flete y, si se escribió el total de
     * la factura, si cuadra (10-dic-2026).
     */
    private static function filaDeTotal(Get $get): HtmlString
    {
        $lineas = (array) ($get('lineas') ?? []);
        $productos = 0;

        foreach ($lineas as $linea) {
            if (is_array($linea) && is_numeric($linea['variante_id'] ?? null)) {
                $productos++;
            }
        }

        $cuantos = $productos === 1 ? '1 producto' : $productos.' productos';
        $cargado = self::calculoDe($lineas, $get('flete'))['importe'];
        $fila = static fn (string $etiqueta, string $valor, string $clase = 'text-gray-950 dark:text-white'): string => '<div class="flex items-baseline justify-end gap-4">'
            .'<span class="text-sm text-gray-500 dark:text-gray-400">'.$etiqueta.'</span>'
            .'<span class="w-36 text-right font-semibold tabular-nums '.$clase.'">'.$valor.'</span></div>';

        $html = '<div class="w-full space-y-1.5 border-t border-gray-200 pt-4 dark:border-white/10">'
            .'<div class="flex flex-wrap items-baseline justify-end gap-x-4 gap-y-1">'
            .'<span class="text-sm text-gray-500 dark:text-gray-400">'.e($cuantos).' · Total cargado</span>'
            .'<span class="w-36 text-right text-2xl font-bold tabular-nums text-primary-600 dark:text-primary-400">'.e(Dinero::formatear($cargado)).'</span>'
            .'</div>';

        if (is_numeric($get('flete')) && Dinero::comparar($get('flete'), '0') > 0) {
            $html .= $fila('Flete · repartido en el costo', e(Dinero::formatear($get('flete'))));
        }

        if (is_numeric($get('total_factura'))) {
            $html .= $fila('La factura dice', e(Dinero::formatear($get('total_factura'))));
            $diferencia = self::textoDeDiferencia($get);
            $html .= $diferencia === null
                ? '<div class="text-right text-sm font-semibold text-success-600 dark:text-success-400">✓ Cuadra con la factura</div>'
                : '<div class="text-right text-sm font-semibold text-warning-600 dark:text-warning-400">⚠ '.e($diferencia).'</div>';
        }

        return new HtmlString($html.'</div>');
    }

    // ── Apoyo ─────────────────────────────────────────────────────────────

    /**
     * Una vez por request y por variante: cada línea pregunta por su variante
     * desde tres celdas (etiqueta, ayuda, subtotal) y el total vuelve a
     * preguntar. Sin esto, una entrada de 30 líneas son cientos de queries
     * en cada tecla.
     */
    private static function cargar(int $varianteId): ?Variante
    {
        return once(fn (): ?Variante => Variante::query()
            ->with([
                'producto:id,nombre,unidad_id,categoria_id,ganancia,controla_vencimiento',
                'producto.unidad:id,nombre,abreviatura',
                // Con su ganancia: la libra al 20 %, el quintal al 15 (5-dic-2026).
                'base:id,variante_base_id,controla_existencia,precio_venta,tasa_isv,ganancia',
            ])
            ->find($varianteId));
    }

    /**
     * ¿La línea es de un producto que lleva lotes con vencimiento?
     */
    public static function controlaVencimiento(mixed $varianteId): bool
    {
        if (! is_numeric($varianteId)) {
            return false;
        }

        return (bool) self::cargar((int) $varianteId)?->producto->controla_vencimiento;
    }

    /**
     * Lo que hay hoy de la base y a qué costo promedio. Null si no lleva
     * inventario.
     *
     * @return array{cantidad: string, costo: string}|null
     */
    private static function existenciaDe(Variante $variante): ?array
    {
        $tiendaId = Tienda::query()->activas()->orderBy('id')->value('id');

        if (! is_numeric($tiendaId) || ! $variante->varianteDeExistencia()->controla_existencia) {
            return null;
        }

        $fila = Existencia::query()
            ->where('tienda_id', $tiendaId)
            ->where('variante_id', $variante->varianteDeExistencia()->id)
            ->first(['cantidad', 'costo_promedio']);

        return $fila instanceof Existencia
            ? ['cantidad' => (string) $fila->cantidad, 'costo' => (string) $fila->costo_promedio]
            : ['cantidad' => '0', 'costo' => '0'];
    }

    /**
     * "3*" o "1.5*" al principio: la cantidad, como en la caja.
     *
     * @return array{0: string, 1: string} [cantidad, resto del texto]
     */
    public static function separarCantidad(string $texto): array
    {
        if (preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*\*\s*(.*)$/u', $texto, $m) === 1) {
            $cantidad = Cantidad::leer($m[1]);

            if ($cantidad !== null) {
                return [Cantidad::formatear($cantidad), trim($m[2])];
            }
        }

        return ['1', trim($texto)];
    }
}
