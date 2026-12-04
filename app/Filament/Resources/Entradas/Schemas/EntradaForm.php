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
use App\Services\Catalogo\PrecioSugeridoService;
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
 * Cada línea dice, con palabras, cuánto entra al estante y a cuánto sale cada
 * unidad, y avisa si lo que se pagó ya no deja margen contra el precio de
 * venta. Es el momento de enterarse de que el proveedor subió el precio: no
 * cuando la venta ya salió a pérdida.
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
                        ->helperText('La de la factura del proveedor. Puede ser de ayer.'),

                    /*
                     * Del catálogo de proveedores (3-dic-2026): con texto
                     * suelto, "Distribuidora Occidente" y "distribuidora
                     * occidente" eran dos y el historial de compras no sumaba.
                     * El que llega por primera vez se crea desde acá mismo.
                     */
                    Select::make('proveedor_id')
                        ->label('Proveedor')
                        ->placeholder('Buscá o creá el proveedor')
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
                        ->placeholder('Opcional: faltó un fardo, vino golpeado, se pagó al contado…')
                        ->columnSpanFull(),
                ]),

            Section::make('Lo que llegó')
                ->icon('heroicon-o-cube')
                ->description('El costo va sin ISV si la tienda recupera el crédito fiscal de sus compras, y con ISV si no. Siempre igual: de eso depende el margen.')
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
                            TableColumn::make('Producto')->markAsRequired()->verticalAlignment(VerticalAlignment::Start),
                            TableColumn::make('Cantidad')->width('7rem')->markAsRequired()->verticalAlignment(VerticalAlignment::Start),
                            TableColumn::make('Costo de cada uno')->width('9.5rem')->markAsRequired()->verticalAlignment(VerticalAlignment::Start),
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
                                    ->helperText(fn (Get $get): ?string => is_numeric($get('variante_id')) ? self::ayudaDeProducto((int) $get('variante_id')) : null)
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
     */
    public static function porCodigo(string $texto): ?int
    {
        if (! CodigoBarras::pareceCodigo($texto)) {
            return null;
        }

        $id = CodigoBarra::query()
            ->where('codigo', CodigoBarras::normalizar($texto))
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
     * Debajo del producto: cuánto hay hoy y a cuánto se vende. Con eso a la
     * vista se nota si el camión trajo de más o si el precio quedó viejo.
     */
    public static function ayudaDeProducto(int $varianteId): ?string
    {
        $variante = self::cargar($varianteId);

        if (! $variante instanceof Variante) {
            return null;
        }

        $partes = [];
        $unidad = $variante->producto->unidad;
        $hay = self::existenciaDe($variante);

        if ($hay !== null && $unidad instanceof Unidad) {
            $partes[] = 'Hay '.$unidad->enTexto($hay);
        }

        if (Dinero::comparar($variante->precio_venta, '0') > 0) {
            $partes[] = 'se vende a '.Dinero::formatear($variante->precio_venta);
        }

        return $partes === [] ? null : implode(' · ', $partes);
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
     * El subtotal y, debajo, lo que de verdad entra al estante: "entran 100
     * libras · L 8.50 por libra". El costo por libra es el que va al costo
     * promedio; verlo antes de guardar ataja el error de dedo. Y si el costo
     * ya no deja margen contra el precio de venta, lo dice en rojo.
     */
    private static function celdaDeSubtotal(mixed $varianteId, mixed $cantidad, mixed $costo): HtmlString
    {
        $subtotal = Dinero::formatear(Dinero::multiplicar($cantidad ?? 0, $costo ?? 0));
        $variante = is_numeric($varianteId) ? self::cargar((int) $varianteId) : null;

        $html = '<div class="w-full space-y-1 text-right leading-tight">'
            .'<div class="text-base font-semibold tabular-nums">'.e($subtotal).'</div>';

        if ($variante instanceof Variante) {
            $detalle = self::detalleDeLinea($variante, $cantidad, $costo);

            if ($detalle !== null) {
                $html .= '<div class="text-xs text-gray-500 dark:text-gray-400">'.e($detalle).'</div>';
            }

            $margen = self::margenDe($variante, $costo);

            if ($margen !== null) {
                $html .= Dinero::comparar($margen, '0') <= 0
                    ? '<div class="text-xs font-semibold text-danger-600 dark:text-danger-400">Cuesta más de lo que se vende</div>'
                    : '<div class="text-xs text-gray-500 dark:text-gray-400">margen '.e(self::porcentaje($margen)).'</div>';
            }
        }

        return new HtmlString($html.'</div>');
    }

    private static function detalleDeLinea(Variante $variante, mixed $cantidad, mixed $costo): ?string
    {
        if (! $variante->varianteDeExistencia()->controla_existencia) {
            return 'no lleva inventario: no suma existencia';
        }

        $unidad = $variante->producto->unidad;

        if (! $unidad instanceof Unidad || Dinero::comparar($cantidad ?? 0, '0') <= 0) {
            return null;
        }

        $factor = $variante->variante_base_id !== null ? $variante->factor_base : '1';
        $entran = $unidad->enTexto(Dinero::multiplicar($cantidad, $factor));
        $texto = (str_starts_with($entran, '1 ') ? 'entra ' : 'entran ').$entran;

        if ($variante->variante_base_id !== null && Dinero::comparar($costo ?? 0, '0') > 0) {
            $texto .= ' · '.Dinero::formatearCosto(Dinero::dividir($costo, $factor)).' por '.mb_strtolower($unidad->nombre);
        }

        /*
         * Precio sugerido (3-dic-2026): si con este costo la ganancia
         * configurada pide un precio más alto que el del estante, se dice
         * acá, mientras se registra. Se aplica después en Existencias.
         */
        $base = $variante->varianteDeExistencia();
        // La base viene cargada con lo justo: el producto es el mismo.
        $base->setRelation('producto', $variante->producto);

        if (Dinero::comparar($costo ?? 0, '0') > 0) {
            $sugerido = app(PrecioSugeridoService::class)->sugerido($base, Dinero::dividir($costo, $factor));

            if ($sugerido !== null && Dinero::comparar($base->precio_venta, $sugerido) < 0) {
                $texto .= ' · precio sugerido '.Dinero::formatear($sugerido);
            }
        }

        return $texto;
    }

    /**
     * Margen del costo contra el precio de venta SIN ISV de la misma
     * presentación (el 15 % es del SAR, no de la tienda). Si la presentación
     * no tiene precio —el quintal que no se vende entero—, se compara por
     * unidad contra el precio de la base. Null si no hay contra qué comparar.
     */
    private static function margenDe(Variante $variante, mixed $costo): ?string
    {
        if (Dinero::comparar($costo ?? 0, '0') <= 0) {
            return null;
        }

        $precio = $variante->precio_venta;
        $tasa = $variante->tasa_isv;
        $costoComparable = $costo;
        $base = $variante->base;

        if (Dinero::comparar($precio, '0') <= 0 && $base instanceof Variante && Dinero::comparar($base->precio_venta, '0') > 0) {
            $precio = $base->precio_venta;
            $tasa = $base->tasa_isv;
            $costoComparable = Dinero::dividir($costo, $variante->factor_base);
        }

        if (Dinero::comparar($precio, '0') <= 0) {
            return null;
        }

        $sinIsv = Dinero::dividir($precio, Dinero::sumar('1', $tasa));

        return Dinero::dividir(Dinero::restar($sinIsv, $costoComparable), $sinIsv);
    }

    private static function filaDeTotal(mixed $lineas): HtmlString
    {
        $productos = 0;
        $aPerdida = 0;

        foreach (is_array($lineas) ? $lineas : [] as $linea) {
            if (! is_array($linea) || ! is_numeric($linea['variante_id'] ?? null)) {
                continue;
            }

            $productos++;
            $variante = self::cargar((int) $linea['variante_id']);
            $margen = $variante instanceof Variante ? self::margenDe($variante, $linea['costo_unitario'] ?? null) : null;

            if ($margen !== null && Dinero::comparar($margen, '0') <= 0) {
                $aPerdida++;
            }
        }

        $cuantos = $productos === 1 ? '1 producto' : $productos.' productos';
        $alerta = $aPerdida === 0 ? '' : '<span class="text-sm font-semibold text-danger-600 dark:text-danger-400">'
            .($aPerdida === 1 ? '1 cuesta más de lo que se vende' : $aPerdida.' cuestan más de lo que se venden')
            .' · revisá el precio</span>';

        return new HtmlString(
            '<div class="flex w-full flex-wrap items-baseline justify-end gap-x-4 gap-y-1 border-t border-gray-200 pt-4 dark:border-white/10">'
            .$alerta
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
                // La ganancia de la categoría, para el precio sugerido (3-dic-2026).
                'producto.categoria:id,ganancia',
                'base:id,controla_existencia,precio_venta,tasa_isv',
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

    private static function existenciaDe(Variante $variante): ?string
    {
        $tiendaId = Tienda::query()->activas()->orderBy('id')->value('id');

        if (! is_numeric($tiendaId) || ! $variante->varianteDeExistencia()->controla_existencia) {
            return null;
        }

        $cantidad = Existencia::query()
            ->where('tienda_id', $tiendaId)
            ->where('variante_id', $variante->varianteDeExistencia()->id)
            ->value('cantidad');

        return is_string($cantidad) ? $cantidad : '0';
    }

    private static function porcentaje(string $fraccion): string
    {
        $valor = Dinero::redondear(Dinero::multiplicar($fraccion, '100'), 1);

        return rtrim(rtrim($valor, '0'), '.').' %';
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
