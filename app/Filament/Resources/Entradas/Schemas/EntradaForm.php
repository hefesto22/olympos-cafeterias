<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Schemas;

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
use App\Support\Dinero;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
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

                    // Una línea y no un cuadro de texto: casi nunca se usa, y
                    // cuando se usa es "faltó un fardo".
                    TextInput::make('notas')
                        ->label('Notas')
                        ->maxLength(1000)
                        ->placeholder('Opcional')
                        ->columnSpanFull(),
                ]),

            Section::make('Lo que llegó')
                ->icon('heroicon-o-cube')
                ->description('Costo sin ISV si recuperás crédito fiscal; si no, con ISV.')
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
                            TableColumn::make('Subtotal')->width('15rem')->alignment(Alignment::End)->verticalAlignment(VerticalAlignment::Start),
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
                                    ->getSearchResultsUsing(fn (string $search): array => self::buscar($search))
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
                            TextEntry::make('subtotal')
                                ->hiddenLabel()
                                ->html()
                                ->state(fn (Get $get): HtmlString => self::celdaDeSubtotal(
                                    $get('variante_id'),
                                    $get('cantidad'),
                                    $get('costo_unitario'),
                                )),
                        ]),

                    TextEntry::make('total_estimado')
                        ->hiddenLabel()
                        ->html()
                        ->columnSpanFull()
                        ->state(fn (Get $get): HtmlString => self::filaDeTotal($get('lineas'))),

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
    public static function buscar(string $texto, int $limite = 20): array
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
            ->whereNull('productos.deleted_at')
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
            $nombre .= ' — no lleva inventario';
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
            $texto .= ' · Costo prom. '.Dinero::formatear($hoy['costo']).'/'.self::abreviatura($unidad);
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
     * El costo de la última compra de esta MISMA presentación, sin contar las
     * entradas anuladas. Null si nunca se compró.
     */
    public static function ultimoCosto(int $varianteId): ?string
    {
        $costo = EntradaLinea::query()
            ->join('entradas', 'entradas.id', '=', 'entrada_lineas.entrada_id')
            ->where('entrada_lineas.variante_id', $varianteId)
            ->where('entradas.estado', '!=', EstadoEntrada::Anulada->value)
            ->orderByDesc('entradas.fecha_operacion')
            ->orderByDesc('entradas.id')
            ->value('entrada_lineas.costo_unitario');

        return is_string($costo) ? Dinero::redondear($costo, 2) : null;
    }

    /**
     * El subtotal y, debajo, el costo: lo que cuesta cada libra de esta
     * compra y a cuánto queda el promedio ponderado con lo que ya había
     * (§8.3 #7): «L 18.00/lb → prom. L 16.47/lb». Ver la libra antes de
     * guardar ataja el error de dedo en el costo del quintal.
     */
    private static function celdaDeSubtotal(mixed $varianteId, mixed $cantidad, mixed $costo): HtmlString
    {
        $subtotal = Dinero::formatear(Dinero::multiplicar($cantidad ?? 0, $costo ?? 0));
        $variante = is_numeric($varianteId) ? self::cargar((int) $varianteId) : null;

        $html = '<div class="w-full space-y-1 text-right leading-tight">'
            .'<div class="text-base font-semibold tabular-nums">'.e($subtotal).'</div>';

        $detalle = $variante instanceof Variante ? self::detalleDeCosto($variante, $cantidad, $costo) : null;

        if ($detalle !== null) {
            $html .= '<div class="whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">'.e($detalle).'</div>';
        }

        return new HtmlString($html.'</div>');
    }

    /**
     * «L 18.00/lb → prom. L 16.47/lb», «L 12.50/u», «→ prom. L 45.00/u» o
     * «sin inventario». Null si no hay nada que agregar al subtotal.
     */
    private static function detalleDeCosto(Variante $variante, mixed $cantidad, mixed $costo): ?string
    {
        if (! $variante->varianteDeExistencia()->controla_existencia) {
            return 'sin inventario';
        }

        $unidad = $variante->producto->unidad;

        if (! $unidad instanceof Unidad || Dinero::comparar($costo ?? 0, '0') <= 0) {
            return null;
        }

        $abreviatura = self::abreviatura($unidad);
        $factor = $variante->variante_base_id !== null ? $variante->factor_base : '1';
        $porUnidad = Dinero::dividir($costo, $factor);
        $entran = Dinero::multiplicar(Dinero::comparar($cantidad ?? 0, '0') > 0 ? $cantidad : '0', $factor);
        $promedio = self::costoDespuesDeEntrar($variante->varianteDeExistencia(), $entran, $porUnidad);

        $partes = [];

        // De un empaque se dice lo que sale cada libra: el costo del quintal
        // no se compara de un vistazo con el de la libra.
        if ($variante->variante_base_id !== null) {
            $partes[] = Dinero::formatear($porUnidad).'/'.$abreviatura;
        }

        if (Dinero::redondear($promedio) !== Dinero::redondear($porUnidad)) {
            $partes[] = 'prom. '.Dinero::formatear($promedio).'/'.$abreviatura;
        }

        return $partes === [] ? null : implode(' → ', $partes);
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

    private static function filaDeTotal(mixed $lineas): HtmlString
    {
        $productos = 0;

        foreach (is_array($lineas) ? $lineas : [] as $linea) {
            if (is_array($linea) && is_numeric($linea['variante_id'] ?? null)) {
                $productos++;
            }
        }

        $cuantos = $productos === 1 ? '1 producto' : $productos.' productos';

        return new HtmlString(
            '<div class="flex w-full flex-wrap items-baseline justify-end gap-x-4 gap-y-1 border-t border-gray-200 pt-4 dark:border-white/10">'
            .'<span class="text-sm text-gray-500 dark:text-gray-400">'.e($cuantos).' · Total de la entrada</span>'
            .'<span class="text-2xl font-bold tabular-nums text-primary-600 dark:text-primary-400">'.e(self::total($lineas)).'</span>'
            .'</div>'
        );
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

    private static function total(mixed $lineas): string
    {
        $total = Dinero::n(0);

        foreach (is_array($lineas) ? $lineas : [] as $linea) {
            if (is_array($linea)) {
                $total = Dinero::sumar($total, Dinero::multiplicar($linea['cantidad'] ?? 0, $linea['costo_unitario'] ?? 0));
            }
        }

        return Dinero::formatear($total);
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
