<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Filament\Schemas\Components\MontoField;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\CodigoBarra;
use App\Models\GrupoModificador;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Caja\CerrarCajaService;
use App\Services\Venta\CalculadoraDeVenta;
use App\Services\Venta\CarritoService;
use App\Services\Venta\CobrarVentaService;
use App\Support\Dinero;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * PANTALLA DE VENTA (§14).
 *
 * El flujo que manda, y al que todo lo demás se subordina:
 *
 *     escanear → escanear → escanear → F2 → efectivo → Enter → imprime
 *
 * SIN TOCAR EL MOUSE. Por eso el foco vuelve siempre al buscador, el Enter
 * agrega, y F2 abre el cobro. Se diseñó para PC porque §8.7 #8 quedó
 * respondida: "una caja que es la de la computadora".
 *
 * ── Por qué la lógica vive acá y no en un componente aparte ──────────────
 * Una Page de Filament YA es un componente Livewire. Anidar otro solo para
 * esto agregaría una capa de eventos entre el teclado y la pantalla, y §14
 * pide que agregar un producto se sienta instantáneo (<300 ms percibidos).
 *
 * ── Esta clase NO calcula ni escribe ─────────────────────────────────────
 * Los totales los da CalculadoraDeVenta y la venta la escribe
 * CobrarVentaService (§11: la Page es orquestación delgada). Acá solo vive el
 * estado de lo que la cajera está armando.
 *
 * ── Métodos, no propiedades computadas ───────────────────────────────────
 * Livewire cachea las propiedades computadas (`getXProperty`) durante todo el
 * request. Al cobrar se vaciaba el carrito y el panel seguía mostrando el
 * total viejo, porque el valor ya se había leído antes en el mismo ciclo.
 * Como métodos normales se recalculan siempre — y de paso PHPStan los entiende
 * sin declarar propiedades mágicas.
 */
class PuntoDeVentaPage extends Page
{
    /*
     * Cierra la página con su permiso de Shield: sin él, ni aparece en la
     * barra lateral ni responde por URL. Sin este trait, Filament deja entrar
     * a cualquiera que esté autenticado.
     */
    use HasPageShield;

    protected string $view = 'filament.pages.punto-de-venta';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    public string $busqueda = '';

    /** @var array<int, array<string, mixed>> */
    public array $lineas = [];

    /**
     * Producto cuyas presentaciones se están eligiendo. Null = ninguno.
     *
     * Un producto con una sola variante se agrega de una; con varias, hay que
     * elegir. Obligar a buscar por nombre en cada venta es exactamente lo que
     * §14 manda evitar.
     */
    public ?int $eligiendo = null;

    /**
     * Índice de la línea del carrito cuyos extras se están editando.
     * Null = no hay ninguna abierta.
     */
    public ?int $modificando = null;

    /**
     * Selección en curso del modal, agrupada por grupo: id_grupo => [id_mod…].
     *
     * Vive aparte de la línea a propósito: mientras el modal está abierto la
     * cajera puede marcar y desmarcar, y la línea solo cambia cuando confirma.
     * Cancelar tiene que dejar el carrito exactamente como estaba.
     *
     * @var array<int, array<int, int>>
     */
    public array $seleccionMods = [];

    public string $errorMods = '';

    public bool $cobrando = false;

    /**
     * Las formas que la cajera puede elegir en el cobro.
     *
     * `mixto` NO es una forma de pago: es la señal de que hay más de una. Lo
     * que se guarda en la venta son los pagos concretos, uno por línea (§8.4).
     */
    public const FORMAS = [
        'efectivo'      => 'Efectivo',
        'tarjeta'       => 'Tarjeta',
        'transferencia' => 'Transf.',
        'mixto'         => 'Mixto',
    ];

    public string $formaPago = 'efectivo';

    public string $efectivo = '';

    public string $tarjeta = '';

    public string $transferencia = '';

    /**
     * Últimos dígitos del plástico y número de la transferencia. Van por
     * separado porque en un pago mixto conviven, y una sola referencia para
     * los dos no identifica a ninguno cuando hay que buscar el movimiento.
     */
    public string $referenciaTarjeta = '';

    public string $referenciaTransferencia = '';

    /**
     * Facturar a nombre de alguien (§8.5).
     *
     * Apagado por defecto: la enorme mayoría de los cafés se venden a público
     * general, y pedirle el RTN a cada clienta sería absurdo. Se enciende
     * cuando alguien lo pide.
     */
    public bool $conRtn = false;

    /**
     * A quién se le emite: `final` o `rtn`.
     *
     * Son las dos únicas respuestas posibles a la pregunta que la cajera hace
     * en voz alta —"¿a consumidor final o con RTN?"— y por eso están las dos
     * a la vista en el modal. La factura SIEMPRE sale a nombre de alguien: sin
     * RTN, ese alguien es «Consumidor Final», y así se imprime.
     */
    public string $tipoCliente = 'final';

    public ?int $clienteId = null;

    public string $clienteNombre = '';

    public string $clienteRtn = '';

    /**
     * Coincidencias mientras teclea. La cajera elige de la lista en vez de
     * volver a dictar catorce dígitos.
     *
     * @var array<int, array{id: int, nombre: string, rtn: string|null}>
     */
    public array $clientesSugeridos = [];

    public string $errorCliente = '';

    public ?int $sesionId = null;

    public string $montoApertura = '500.00';

    /**
     * Resultado del último arqueo, para mostrarlo DESPUÉS de contar.
     *
     * @var array<string, string>
     */
    public array $cierre = [];

    /**
     * Se genera una vez por venta en curso. El doble clic manda la MISMA
     * clave, y CobrarVentaService devuelve la venta que ya existe en vez de
     * cobrar dos veces (§8.3 #4).
     */
    public string $claveIdempotencia = '';

    public function getTitle(): string
    {
        return 'Punto de venta';
    }

    public static function getNavigationLabel(): string
    {
        return 'Vender';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationSort(): ?int
    {
        return 0;
    }

    /**
     * Los datos del turno, bajo el título.
     *
     * Ocupaban una tarjeta entera en la columna derecha y empujaban el cobro
     * fuera de la pantalla. Son información de referencia —quién abrió, con
     * cuánto, qué día de caja— y no algo que se mire mientras se cobra: acá
     * están a la vista sin robarle espacio a lo que sí se toca.
     */
    public function getSubheading(): ?string
    {
        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            return null;
        }

        return sprintf(
            'Turno abierto por %s · fondo %s · día de caja %s',
            $sesion->usuario->name,
            Dinero::formatear($sesion->monto_apertura),
            $sesion->fecha_operacion->format('d/m/Y'),
        );
    }

    public function mount(): void
    {
        $this->claveIdempotencia = (string) Str::uuid();
        $this->sesionId = app(AbrirCajaService::class)->abiertaDe($this->tienda())?->id;

        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            return;
        }

        /*
         * §8.4: el carrito se recupera. Si se cayó el internet o la cajera
         * recargó con quince productos escaneados, vuelven todos. No se avisa
         * con una notificación: el carrito lleno EN PANTALLA ya es el mensaje,
         * y un cartel cada vez que vuelve del menú es ruido.
         */
        $this->lineas = app(CarritoService::class)->recuperar($sesion);
    }

    // ── Caja ──────────────────────────────────────────────────────────────

    public function abrirCaja(): void
    {
        try {
            $sesion = app(AbrirCajaService::class)->abrir(
                $this->tienda(),
                $this->usuario(),
                Dinero::redondear($this->montoApertura),
            );

            $this->sesionId = $sesion->id;
            $this->sesionMemo = $sesion;
            // El arqueo del turno anterior ya se leyó: deja de ser relevante.
            $this->cierre = [];

            Notification::make()->title('Caja abierta')->success()->send();
        } catch (GrupoOlympoException $e) {
            $this->avisar($e->getMessage());
        }
    }

    /**
     * Cerrar el turno, con arqueo A CIEGAS (§8.4).
     *
     * El modal pide ÚNICAMENTE lo contado. No muestra el esperado, no lo
     * insinúa y no lo precarga: si la cajera ve el número antes, escribe ese
     * número y el arqueo deja de detectar faltantes. El esperado aparece recién
     * cuando ya no se puede cambiar la respuesta.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('cerrarCaja')
                ->label('Cerrar caja')
                ->icon('heroicon-o-lock-closed')
                ->color('gray')
                ->visible(fn (): bool => $this->sesion() instanceof CajaSesion)
                ->modalHeading('Arqueo de cierre')
                ->modalDescription('Contá el efectivo de la caja ANTES de escribir. El sistema te muestra el esperado recién después de confirmar: así el arqueo sirve para encontrar diferencias y no para taparlas.')
                ->modalSubmitActionLabel('Cerrar el turno')
                ->modalIcon('heroicon-o-lock-closed')
                ->schema([
                    MontoField::make('monto_contado', 'Efectivo contado')
                        ->helperText('Billetes y monedas que hay en la caja en este momento, incluido el fondo inicial.')
                        ->autofocus(),
                    Textarea::make('notas')
                        ->label('Notas del cierre')
                        ->placeholder('Opcional: algo que explique una diferencia.')
                        ->rows(2)
                        ->maxLength(500),
                ])
                ->action(function (array $data): void {
                    $notas = trim((string) ($data['notas'] ?? ''));

                    $this->cerrarCaja(
                        (string) ($data['monto_contado'] ?? '0'),
                        $notas === '' ? null : $notas,
                    );
                }),
        ];
    }

    public function cerrarCaja(string $montoContado, ?string $notas = null): void
    {
        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            return;
        }

        /*
         * Un carrito armado es una venta que nadie cobró. Cerrar la caja acá la
         * borraría sin dejar rastro, y el faltante aparecería en el arqueo sin
         * explicación. Se avisa y no se cierra.
         */
        if ($this->lineas !== []) {
            $this->avisar('Hay una venta a medio armar. Cobrala o vaciala antes de cerrar la caja.');

            return;
        }

        try {
            $cerrada = app(CerrarCajaService::class)->cerrar(
                sesion: $sesion,
                usuario: $this->usuario(),
                montoContado: Dinero::redondear($montoContado),
                notas: $notas,
            );
        } catch (GrupoOlympoException $e) {
            $this->avisar($e->getMessage());

            return;
        }

        $this->cierre = [
            'numero'     => (string) $cerrada->id,
            'fecha'      => $cerrada->fecha_operacion->format('d/m/Y'),
            'apertura'   => Dinero::redondear($cerrada->monto_apertura),
            'efectivo'   => Dinero::redondear($cerrada->total_efectivo),
            'tarjeta'    => Dinero::redondear($cerrada->total_tarjeta),
            'esperado'   => $cerrada->efectivoEsperado(),
            'contado'    => Dinero::redondear($cerrada->monto_contado ?? '0'),
            'diferencia' => Dinero::redondear($cerrada->diferencia ?? '0'),
        ];

        // La pantalla vuelve sola al estado "sin caja": no hay turno, no se
        // cobra. El arqueo queda arriba hasta que abra el siguiente.
        $this->sesionId = null;
        $this->sesionMemo = null;

        Notification::make()->title('Turno cerrado')->success()->send();
    }

    private ?CajaSesion $sesionMemo = null;

    /**
     * La vista la consulta varias veces por render, así que se memoriza dentro
     * del request. Es propiedad privada: Livewire solo serializa las públicas,
     * y el memo muere con el ciclo.
     */
    public function sesion(): ?CajaSesion
    {
        if ($this->sesionId === null) {
            return null;
        }

        return $this->sesionMemo ??= CajaSesion::find($this->sesionId);
    }

    // ── Búsqueda y carrito ────────────────────────────────────────────────

    /**
     * Enter en el buscador.
     *
     * Tres desenlaces, en orden de qué tan seguro está el sistema:
     *   1. El texto ES un código de barras o un SKU → se agrega, sin preguntar.
     *      Ese es el disparo del lector y no debe pedir confirmación.
     *   2. Filtró hasta dejar UN producto de UNA presentación → se agrega.
     *      Confirmar entre una sola opción es fricción pura.
     *   3. Cualquier otra cosa → el texto queda como filtro de la cuadrícula y
     *      la cajera toca lo que quiere. Nunca se adivina.
     */
    public function buscar(?string $texto = null): void
    {
        /*
         * El texto llega COMO PARÁMETRO, no por wire:model.
         *
         * `wire:model` es diferido en Livewire 3+: al enviar el formulario el
         * servidor recibía la propiedad vacía y la búsqueda salía en falso.
         * Pasarlo en la llamada elimina la sincronización del medio — y es
         * además lo correcto para un lector de códigos, que teclea rapidísimo
         * y manda Enter sin esperar a nadie.
         */
        $texto = trim($texto ?? $this->busqueda);

        if ($texto === '') {
            $this->limpiarBusqueda();

            return;
        }

        $variante = $this->porCodigoExacto($texto);

        if ($variante instanceof Variante) {
            $this->agregar($variante->id);

            return;
        }

        $this->busqueda = $texto;

        $menu = $this->catalogo();

        if (count($menu) !== 1 || count($menu[0]['productos']) !== 1) {
            return;
        }

        $unico = $menu[0]['productos'][0];

        if (count($unico['variantes']) === 1) {
            $this->agregar($unico['variantes'][0]['id']);

            return;
        }

        // Un solo producto pero con varios tamaños: se abren las opciones.
        $this->eligiendo = $unico['id'];
    }

    /**
     * Cada tecla del buscador (con debounce en la vista).
     *
     * Solo mueve el filtro de la cuadrícula: NO agrega nada. Agregar es
     * siempre un acto explícito — Enter o un toque en la tarjeta. Un buscador
     * que agrega mientras se teclea vende cosas que nadie pidió.
     */
    public function filtrar(?string $texto = null): void
    {
        $this->busqueda = trim($texto ?? '');
        $this->eligiendo = null;
    }

    /**
     * El menú completo agrupado por categoría, filtrado por lo que haya
     * escrito en el buscador.
     *
     * Es lo que la cajera ve todo el día: las tarjetas están SIEMPRE en
     * pantalla y el buscador solo recorta. Obligar a teclear el nombre de cada
     * café antes de poder tocarlo es el error que §14 manda evitar.
     *
     * Se consulta en cada render. Para una cafetería son decenas de productos
     * y tres queries con eager loading — más barato que mantener un cache que
     * se desincronice cuando la dueña cambia un precio a media mañana.
     *
     * @return array<int, array{
     *     nombre: string,
     *     productos: array<int, array{
     *         id: int,
     *         nombre: string,
     *         imagen: string|null,
     *         desde: string,
     *         variantes: array<int, array{id: int, nombre: string|null, precio: string}>
     *     }>
     * }>
     */
    public function catalogo(): array
    {
        $filtro = trim($this->busqueda);

        $consulta = Producto::query()
            ->activos()
            ->with([
                'imagenPrincipal',
                'variantes' => fn ($q) => $q->where('activo', true)->orderBy('precio_venta'),
            ])
            ->orderBy('orden_menu')
            ->orderBy('nombre');

        if ($filtro !== '') {
            $consulta->whereIn('id', $this->idsQueCoinciden($filtro));
        }

        $productos = $consulta->get()->groupBy('categoria_id');

        if ($productos->isEmpty()) {
            return [];
        }

        $categorias = Categoria::query()
            ->whereIn('id', $productos->keys()->all())
            ->where('activa', true)
            ->orderBy('orden')
            ->get(['id', 'nombre']);

        $salida = [];

        foreach ($categorias as $categoria) {
            $tarjetas = [];

            foreach ($productos->get($categoria->id) ?? [] as $producto) {
                $variantes = [];

                foreach ($producto->variantes as $variante) {
                    $variantes[] = [
                        'id'     => (int) $variante->id,
                        'nombre' => $variante->nombre_variante,
                        'precio' => (string) $variante->precio_venta,
                    ];
                }

                // Sin variante activa no hay precio, y sin precio no hay venta.
                // Una tarjeta que al tocarla no hace nada es peor que no estar.
                if ($variantes === []) {
                    continue;
                }

                $tarjetas[] = [
                    'id'     => (int) $producto->id,
                    'nombre' => $producto->nombre,
                    'imagen' => $producto->imagenPrincipal?->url,
                    // Ordenadas por precio: la primera es la más barata, y es
                    // el número que va en la tarjeta cuando hay varios tamaños.
                    'desde'     => $variantes[0]['precio'],
                    'variantes' => $variantes,
                ];
            }

            if ($tarjetas === []) {
                continue;
            }

            $salida[] = [
                'nombre'    => $categoria->nombre,
                'productos' => $tarjetas,
            ];
        }

        return $salida;
    }

    /**
     * Ids de los productos que matchean el buscador: por su propio nombre o
     * por el de su categoría. Escribir "café" tiene que traer la categoría
     * entera, no solo lo que se llame así.
     *
     * Se resuelve en dos queries y se cruza con un whereIn en vez de meter un
     * OR adentro del where. Un OR mal agrupado queda
     * "activo = true AND nombre ILIKE … OR categoría ILIKE …": el OR se come
     * la condición de activo y aparecen en el menú productos que la dueña ya
     * dio de baja. Dos queries baratas valen más que ese riesgo.
     *
     * @return array<int, int>
     */
    private function idsQueCoinciden(string $filtro): array
    {
        $porNombre = Producto::query()
            ->where('nombre', 'ilike', "%{$filtro}%")
            ->pluck('id');

        $porCategoria = Producto::query()
            ->whereIn('categoria_id', Categoria::query()
                ->where('nombre', 'ilike', "%{$filtro}%")
                ->pluck('id'))
            ->pluck('id');

        /** @var array<int, int> $ids */
        $ids = $porNombre->merge($porCategoria)->unique()->values()->all();

        return $ids;
    }

    /**
     * Toque en una tarjeta del menú.
     *
     * Con una sola presentación se agrega directo — pedir confirmación para
     * elegir entre una opción es fricción pura. Con varias, se despliegan.
     */
    public function elegirProducto(int $productoId): void
    {
        $variantes = Variante::query()
            ->activas()
            ->where('producto_id', $productoId)
            ->get(['id']);

        if ($variantes->count() === 1) {
            $this->agregar((int) $variantes->first()->id);

            return;
        }

        $this->eligiendo = $this->eligiendo === $productoId ? null : $productoId;
    }

    public function cerrarSeleccion(): void
    {
        $this->eligiendo = null;
    }

    /**
     * Escape. Cierra lo que esté abierto, de adentro hacia afuera: primero las
     * presentaciones, y solo si no había ninguna abierta, el cobro. Un Escape
     * que cancela el cobro cuando la cajera solo quería cerrar un menú le
     * borra el pago a medio escribir.
     */
    public function escapar(): void
    {
        if ($this->modificando !== null) {
            $this->cerrarModificadores();

            return;
        }

        if ($this->eligiendo !== null) {
            $this->eligiendo = null;

            return;
        }

        $this->cobrando = false;
    }

    public function agregar(int $varianteId): void
    {
        $variante = Variante::with('producto:id,nombre')->find($varianteId);

        if (! $variante instanceof Variante) {
            return;
        }

        $this->limpiarBusqueda();
        $this->eligiendo = null;

        /*
         * Si ya está en el carrito SIN extras, sube la cantidad en vez de
         * duplicar la línea: dos cafés iguales son "2×", no dos renglones.
         *
         * La condición exige que la línea existente TAMPOCO tenga extras. Un
         * latte con leche de almendra y un latte simple son dos cosas
         * distintas; fusionarlos cobraría el recargo de más o de menos.
         */
        foreach ($this->lineas as $i => $linea) {
            if ($linea['variante_id'] === $varianteId && $linea['modificadores'] === []) {
                $this->lineas[$i]['cantidad'] = Dinero::redondear(
                    Dinero::sumar($linea['cantidad'], '1'),
                    3
                );

                $this->persistirCarrito();

                return;
            }
        }

        $this->lineas[] = [
            'variante_id'   => $variante->id,
            'descripcion'   => trim($variante->producto->nombre.' '.($variante->nombre_variante ?? '')),
            'cantidad'      => '1.000',
            'precio'        => (string) $variante->precio_venta,
            'tasa'          => (string) $variante->tasa_isv,
            'costo'         => (string) $variante->costo,
            'modificadores' => [],
        ];

        $this->persistirCarrito();

        /*
         * Si el tipo tiene un grupo OBLIGATORIO (min ≥ 1), el modal se abre
         * solo: la línea no está completa sin esa decisión. El perfil de
         * cafetería no tiene ninguno, pero una pizzería que exige elegir masa
         * lo necesita el día uno — y descubrirlo al cobrar es tarde.
         */
        foreach ($this->gruposDe($varianteId) as $grupo) {
            if ($grupo['min'] >= 1) {
                $this->abrirModificadores(count($this->lineas) - 1);

                return;
            }
        }
    }

    /**
     * Precio unitario CON los extras sumados.
     *
     * Un shot extra encarece la bebida antes de multiplicar por la cantidad:
     * dos lattes con almendra pagan el recargo dos veces (§8.3). Es la misma
     * regla que aplica CalculadoraDeVenta — acá solo se muestra.
     */
    public function precioDeLinea(int $indice): string
    {
        if (! isset($this->lineas[$indice])) {
            return Dinero::redondear(0);
        }

        /** @var array<int, array<string, mixed>> $extras */
        $extras = $this->lineas[$indice]['modificadores'];

        return Dinero::redondear(
            Dinero::sumar($this->lineas[$indice]['precio'], ...array_column($extras, 'precio_extra'))
        );
    }

    public function totalDeLinea(int $indice): string
    {
        if (! isset($this->lineas[$indice])) {
            return Dinero::redondear(0);
        }

        return Dinero::redondear(
            Dinero::multiplicar($this->precioDeLinea($indice), $this->lineas[$indice]['cantidad'])
        );
    }

    public function sumarCantidad(int $indice, int $delta): void
    {
        if (! isset($this->lineas[$indice])) {
            return;
        }

        $nueva = Dinero::sumar($this->lineas[$indice]['cantidad'], (string) $delta);

        if (Dinero::comparar($nueva, '0', 3) <= 0) {
            $this->quitar($indice);

            return;
        }

        $this->lineas[$indice]['cantidad'] = Dinero::redondear($nueva, 3);
        $this->persistirCarrito();
    }

    public function quitar(int $indice): void
    {
        unset($this->lineas[$indice]);
        // array_values corre los índices: un modal abierto quedaría apuntando
        // a otra línea. Se cierra antes de que eso pase.
        $this->lineas = array_values($this->lineas);
        $this->cerrarModificadores();
        $this->persistirCarrito();
    }

    public function vaciar(): void
    {
        $this->lineas = [];
        $this->cobrando = false;
        $this->cerrarModificadores();
        $this->limpiarBusqueda();
        $this->persistirCarrito();
    }

    // ── Modificadores (D5) ────────────────────────────────────────────────

    /**
     * Extras que aplican a una variante: cuelgan del TIPO de producto, no del
     * producto. "Tipo de leche" se engancha una vez a `bebida-caliente` y lo
     * heredan los 30 cafés del menú — esa es toda la gracia de D5.
     *
     * @return array<int, array{
     *     id: int,
     *     nombre: string,
     *     min: int,
     *     max: int,
     *     multiple: bool,
     *     opciones: array<int, array{id: int, nombre: string, precio: string}>
     * }>
     */
    private function gruposDe(int $varianteId): array
    {
        if (array_key_exists($varianteId, $this->gruposMemo)) {
            return $this->gruposMemo[$varianteId];
        }

        $variante = Variante::with('producto:id,tipo_producto_id')->find($varianteId);

        if (! $variante instanceof Variante) {
            return $this->gruposMemo[$varianteId] = [];
        }

        $tipoId = $variante->producto->tipo_producto_id;

        $grupos = GrupoModificador::query()
            ->activos()
            ->whereHas('tiposProducto', fn ($q) => $q->where('tipos_producto.id', $tipoId))
            ->with(['modificadores' => fn ($q) => $q->where('activo', true)->orderBy('orden')])
            ->get();

        $salida = [];

        foreach ($grupos as $grupo) {
            $opciones = [];

            foreach ($grupo->modificadores as $modificador) {
                $opciones[] = [
                    'id'     => (int) $modificador->id,
                    'nombre' => $modificador->nombre,
                    'precio' => (string) $modificador->precio_extra,
                ];
            }

            // Un grupo sin opciones activas no se pinta: sería una sección
            // vacía que la cajera tiene que leer para descubrir que no hay nada.
            if ($opciones === []) {
                continue;
            }

            $salida[] = [
                'id'       => (int) $grupo->id,
                'nombre'   => $grupo->nombre,
                'min'      => $grupo->min_selecciones,
                'max'      => $grupo->max_selecciones,
                'multiple' => $grupo->permiteMultiple(),
                'opciones' => $opciones,
            ];
        }

        return $this->gruposMemo[$varianteId] = $salida;
    }

    /**
     * Se consulta varias veces por render (la vista, alternar y guardar).
     * El memo muere con el request: es propiedad privada y Livewire solo
     * serializa las públicas.
     *
     * @var array<int, array<int, array{id: int, nombre: string, min: int, max: int, multiple: bool, opciones: array<int, array{id: int, nombre: string, precio: string}>}>>
     */
    private array $gruposMemo = [];

    /**
     * Los grupos de la línea que está abierta en el modal.
     *
     * @return array<int, array{
     *     id: int,
     *     nombre: string,
     *     min: int,
     *     max: int,
     *     multiple: bool,
     *     opciones: array<int, array{id: int, nombre: string, precio: string}>
     * }>
     */
    public function gruposDeLinea(): array
    {
        if ($this->modificando === null || ! isset($this->lineas[$this->modificando])) {
            return [];
        }

        return $this->gruposDe((int) $this->lineas[$this->modificando]['variante_id']);
    }

    public function abrirModificadores(int $indice): void
    {
        if (! isset($this->lineas[$indice])) {
            return;
        }

        $this->modificando = $indice;
        $this->errorMods = '';
        $this->seleccionMods = [];
        $this->eligiendo = null;

        /** @var array<int, array<string, mixed>> $actuales */
        $actuales = $this->lineas[$indice]['modificadores'];

        foreach ($actuales as $modificador) {
            $grupoId = (int) ($modificador['grupo_id'] ?? 0);
            $modId = (int) ($modificador['modificador_id'] ?? 0);

            if ($grupoId === 0 || $modId === 0) {
                continue;
            }

            $this->seleccionMods[$grupoId][] = $modId;
        }
    }

    /**
     * Marca o desmarca una opción.
     *
     * El grupo se resuelve EN EL SERVIDOR y no se acepta como argumento de la
     * vista: si el máximo viniera del cliente, cualquiera podría mandar más
     * extras de los permitidos manipulando el DOM.
     */
    public function alternarModificador(int $grupoId, int $modificadorId): void
    {
        $grupo = null;

        foreach ($this->gruposDeLinea() as $candidato) {
            if ($candidato['id'] === $grupoId) {
                $grupo = $candidato;

                break;
            }
        }

        if ($grupo === null) {
            return;
        }

        $this->errorMods = '';
        $marcados = $this->seleccionMods[$grupoId] ?? [];

        if (in_array($modificadorId, $marcados, true)) {
            $this->seleccionMods[$grupoId] = array_values(
                array_filter($marcados, static fn (int $id): bool => $id !== $modificadorId)
            );

            return;
        }

        // max = 1 se comporta como radio: la nueva reemplaza a la anterior en
        // vez de rebotar con un error. Nadie quiere desmarcar para marcar.
        if ($grupo['max'] <= 1) {
            $this->seleccionMods[$grupoId] = [$modificadorId];

            return;
        }

        if (count($marcados) >= $grupo['max']) {
            $this->errorMods = "En «{$grupo['nombre']}» se pueden elegir hasta {$grupo['max']}.";

            return;
        }

        $marcados[] = $modificadorId;
        $this->seleccionMods[$grupoId] = $marcados;
    }

    public function estaMarcado(int $grupoId, int $modificadorId): bool
    {
        return in_array($modificadorId, $this->seleccionMods[$grupoId] ?? [], true);
    }

    /**
     * Confirma los extras de la línea.
     *
     * Los nombres y precios se copian DESDE EL CATÁLOGO en este momento y se
     * guardan en la línea. Cuando se cobre, esa copia es la que viaja a la
     * base: el ticket tiene que decir lo que se cobró, aunque mañana la dueña
     * suba el shot extra de 15 a 18 (§8.4).
     *
     * No se fusionan líneas que quedaron idénticas después de editar: la
     * cajera las creó por separado y verlas desaparecer bajo su dedo asusta
     * más de lo que ordena.
     */
    public function guardarModificadores(): void
    {
        $indice = $this->modificando;

        if ($indice === null || ! isset($this->lineas[$indice])) {
            $this->cerrarModificadores();

            return;
        }

        $elegidos = [];

        foreach ($this->gruposDeLinea() as $grupo) {
            $marcados = $this->seleccionMods[$grupo['id']] ?? [];

            if (count($marcados) < $grupo['min']) {
                $this->errorMods = "«{$grupo['nombre']}» es obligatorio: elegí al menos {$grupo['min']}.";

                return;
            }

            // Se recorren las OPCIONES y no lo marcado: así el orden del ticket
            // es el del menú y no el de los clics de la cajera.
            foreach ($grupo['opciones'] as $opcion) {
                if (! in_array($opcion['id'], $marcados, true)) {
                    continue;
                }

                $elegidos[] = [
                    'modificador_id' => $opcion['id'],
                    'grupo_id'       => $grupo['id'],
                    'nombre'         => $opcion['nombre'],
                    'precio_extra'   => $opcion['precio'],
                ];
            }
        }

        $this->lineas[$indice]['modificadores'] = $elegidos;
        $this->cerrarModificadores();
        $this->persistirCarrito();
    }

    /**
     * ¿Esta línea admite extras?
     *
     * Se usa para no ofrecer un botón que abre un modal vacío. Va contra el
     * memo de gruposDe(): en un carrito de seis líneas son seis queries como
     * mucho, y solo de variantes distintas.
     */
    public function admiteExtras(int $indice): bool
    {
        if (! isset($this->lineas[$indice])) {
            return false;
        }

        return $this->gruposDe((int) $this->lineas[$indice]['variante_id']) !== [];
    }

    /**
     * Precio unitario que quedaría si la cajera confirma lo que tiene marcado.
     *
     * Se calcula sobre la selección EN CURSO, no sobre la línea guardada: el
     * número tiene que moverse mientras marca, o el modal no le está diciendo
     * nada a nadie.
     */
    public function precioPrevisto(): string
    {
        if ($this->modificando === null || ! isset($this->lineas[$this->modificando])) {
            return Dinero::redondear(0);
        }

        $extras = [];

        foreach ($this->gruposDeLinea() as $grupo) {
            foreach ($grupo['opciones'] as $opcion) {
                if ($this->estaMarcado($grupo['id'], $opcion['id'])) {
                    $extras[] = $opcion['precio'];
                }
            }
        }

        return Dinero::redondear(
            Dinero::sumar($this->lineas[$this->modificando]['precio'], ...$extras)
        );
    }

    public function cerrarModificadores(): void
    {
        $this->modificando = null;
        $this->seleccionMods = [];
        $this->errorMods = '';
    }

    // ── Cliente y factura con RTN (§8.5) ──────────────────────────────────

    /**
     * Consumidor final o con RTN. Vive DENTRO del modal de cobro: es parte de
     * la misma pregunta que la cajera hace una sola vez —"¿cómo pagás y a
     * nombre de quién?"— y separarla en dos pasos la hacía tocar dos veces.
     */
    public function elegirTipoCliente(string $tipo): void
    {
        if (! in_array($tipo, ['final', 'rtn'], true)) {
            return;
        }

        $this->tipoCliente = $tipo;
        $this->conRtn = $tipo === 'rtn';
        $this->errorCliente = '';

        if ($tipo === 'final') {
            // Consumidor final no guarda nada: la leyenda la pone el papel.
            $this->quitarCliente();
        }
    }

    /**
     * Busca mientras teclea, por RTN o por nombre.
     *
     * El RTN se normaliza a dígitos antes de comparar: la cajera lo escribe
     * como se lo dictan —con guiones, con espacios— y buscar el texto crudo
     * no encontraría al cliente que ya está guardado con otro formato.
     */
    public function buscarCliente(?string $texto = null): void
    {
        $texto = trim($texto ?? '');
        $this->errorCliente = '';
        $this->clienteId = null;

        if (mb_strlen($texto) < 3) {
            $this->clientesSugeridos = [];

            return;
        }

        $digitos = Cliente::normalizarRtn($texto);

        $encontrados = Cliente::query()
            ->activos()
            ->where(function ($consulta) use ($texto, $digitos): void {
                $consulta->where('nombre', 'ilike', "%{$texto}%");

                if ($digitos !== null) {
                    $consulta->orWhere('rtn', 'like', "{$digitos}%");
                }
            })
            ->orderBy('nombre')
            ->limit(6)
            ->get(['id', 'nombre', 'rtn']);

        $this->clientesSugeridos = [];

        foreach ($encontrados as $cliente) {
            $this->clientesSugeridos[] = [
                'id'     => (int) $cliente->id,
                'nombre' => $cliente->nombre,
                'rtn'    => $cliente->rtn,
            ];
        }

        /*
         * Con el RTN completo y una sola coincidencia, se elige solo. Catorce
         * dígitos ya son inequívocos: hacerla tocar la lista después de
         * teclearlos entero es un paso de más con la clienta enfrente.
         */
        if (Cliente::rtnEsValido($texto) && count($this->clientesSugeridos) === 1) {
            $this->elegirCliente($this->clientesSugeridos[0]['id']);
        }
    }

    public function elegirCliente(int $clienteId): void
    {
        $cliente = Cliente::query()->activos()->find($clienteId);

        if (! $cliente instanceof Cliente) {
            return;
        }

        $this->clienteId = $cliente->id;
        $this->clienteNombre = $cliente->nombre;
        $this->clienteRtn = (string) $cliente->rtn;
        $this->clientesSugeridos = [];
        $this->errorCliente = '';
    }

    public function quitarCliente(): void
    {
        $this->clienteId = null;
        $this->clienteNombre = '';
        $this->clienteRtn = '';
        $this->clientesSugeridos = [];
        $this->errorCliente = '';
    }

    /**
     * El cliente que va a llevar la venta, creándolo si hace falta.
     *
     * Tres desenlaces:
     *   · Sin nombre ni RTN → null. Es una venta a público general.
     *   · Con RTN válido → se busca por RTN y, si no existe, se crea. Buscar
     *     primero es lo que evita un cliente duplicado por cada visita.
     *   · Solo nombre, sin RTN → NO se crea nada. El nombre se imprime igual
     *     (queda en el snapshot de la venta), pero llenar la tabla de clientes
     *     con "Juan" sueltos la vuelve inútil para buscar.
     *
     * Devuelve false si algo está mal y ya avisó por qué.
     */
    /**
     * ¿Los datos alcanzan para emitir? Deja el motivo en `errorCliente`.
     *
     * Se valida DOS veces: al confirmar el modal y otra vez antes de cobrar.
     * No es redundancia por las dudas — entre una y otra la cajera puede
     * borrar el nombre desde el resumen, y un RTN mal tecleado que llega al
     * cobro significa anular la factura y quemar un número por un dedazo.
     */
    private function validarCliente(): bool
    {
        $this->errorCliente = '';

        if ($this->clienteId !== null) {
            return true;
        }

        $nombre = trim($this->clienteNombre);
        $rtn = Cliente::normalizarRtn($this->clienteRtn);

        if ($nombre === '' && $rtn === null) {
            $this->errorCliente = 'Escribí el RTN o el nombre de quien compra.';

            return false;
        }

        if ($rtn !== null && ! Cliente::rtnEsValido($rtn)) {
            $this->errorCliente = 'El RTN son 14 dígitos. Revisá el número o dejalo vacío.';

            return false;
        }

        if ($nombre === '') {
            $this->errorCliente = 'Falta el nombre o la razón social: es lo que va impreso en la factura.';

            return false;
        }

        return true;
    }

    /**
     * El cliente que va a llevar la venta, creándolo si hace falta.
     *
     * Tres desenlaces:
     *   · Esta venta no va a nombre de nadie → null.
     *   · Con RTN válido → se busca por RTN y, si no existe, se crea. Buscar
     *     primero es lo que evita un cliente duplicado por cada visita.
     *   · Solo nombre, sin RTN → NO se crea nada. El nombre se imprime igual
     *     (queda en el snapshot de la venta), pero llenar la tabla de clientes
     *     con "Juan" sueltos la vuelve inútil para buscar.
     *
     * Devuelve false si algo está mal y ya avisó por qué.
     */
    private function resolverCliente(): Cliente|false|null
    {
        if (! $this->conRtn) {
            return null;
        }

        if (! $this->validarCliente()) {
            return false;
        }

        if ($this->clienteId !== null) {
            return Cliente::query()->find($this->clienteId);
        }

        $rtn = Cliente::normalizarRtn($this->clienteRtn);

        if ($rtn === null) {
            // Solo nombre: se imprime, no se registra.
            return null;
        }

        return Cliente::firstOrCreate(
            ['rtn' => $rtn],
            ['nombre' => trim($this->clienteNombre), 'activo' => true],
        );
    }

    // ── Totales ───────────────────────────────────────────────────────────

    /**
     * @return array<string, string>
     */
    public function totales(): array
    {
        $calculada = app(CalculadoraDeVenta::class)->calcular($this->lineasDeDominio());

        return [
            'subtotal' => $calculada->subtotal,
            'base'     => $calculada->baseImponible,
            'isv'      => $calculada->isv,
            'total'    => $calculada->total,
        ];
    }

    /**
     * Todo lo que la clienta puso sobre el mostrador, en cualquier forma.
     */
    private function recibido(): string
    {
        return Dinero::sumar($this->efectivo, $this->tarjeta, $this->transferencia);
    }

    public function vuelto(): string
    {
        $vuelto = Dinero::restar($this->recibido(), $this->totales()['total']);

        return Dinero::esNegativo($vuelto) ? Dinero::redondear(0) : Dinero::redondear($vuelto);
    }

    public function falta(): string
    {
        $falta = Dinero::restar($this->totales()['total'], $this->recibido());

        return Dinero::esNegativo($falta) ? Dinero::redondear(0) : Dinero::redondear($falta);
    }

    // ── Cobro ─────────────────────────────────────────────────────────────

    /**
     * F2. Abre el cobro en efectivo, que es como se paga el 90 % de los cafés.
     */
    public function abrirCobro(): void
    {
        if ($this->lineas === [] || $this->sesion() === null) {
            return;
        }

        $this->formaPago = 'efectivo';
        $this->prellenarPago();
        // El modal tapa la pantalla: nada más puede quedar abierto detrás.
        $this->eligiendo = null;
        $this->cerrarModificadores();
        $this->cobrando = true;
    }

    /**
     * Toque en una de las pastillas de forma de pago.
     */
    public function elegirFormaPago(string $forma): void
    {
        if (! array_key_exists($forma, self::FORMAS)) {
            return;
        }

        $this->formaPago = $forma;
        $this->prellenarPago();
    }

    /**
     * Adivina el monto según la forma elegida (§14: "defaults inteligentes").
     *
     * Los montos se limpian SIEMPRE antes de prellenar: sin eso, cambiar de
     * tarjeta a efectivo dejaba los dos cargados y la venta se cobraba por el
     * doble sin que nadie lo notara hasta el arqueo.
     */
    private function prellenarPago(): void
    {
        $total = $this->totales()['total'];

        $this->efectivo = '';
        $this->tarjeta = '';
        $this->transferencia = '';

        if ($this->formaPago === 'efectivo') {
            // Si el total es 87.00, la clienta casi siempre paga con 90 o 100.
            $decenas = (int) ceil((float) $total / 10) * 10;

            $this->efectivo = Dinero::redondear((string) $decenas);

            return;
        }

        /*
         * Tarjeta y transferencia van por el monto EXACTO. No se da vuelto
         * sobre ellas (§8.4) —sería sacar plata de la caja sin respaldo—, así
         * que cualquier otra cifra solo puede ser un error de tipeo.
         */
        if ($this->formaPago === 'tarjeta') {
            $this->tarjeta = Dinero::redondear($total);

            return;
        }

        if ($this->formaPago === 'transferencia') {
            $this->transferencia = Dinero::redondear($total);
        }

        // Mixto queda en cero: cómo se reparte lo decide la clienta, y
        // adivinarlo acá sería estorbar.
    }

    public function cancelarCobro(): void
    {
        $this->cobrando = false;
    }

    public function cobrar(): void
    {
        $sesion = $this->sesion();

        if ($sesion === null || $this->lineas === []) {
            return;
        }

        /*
         * El cliente se resuelve ANTES de tocar el dinero. Si el RTN está mal,
         * la venta no arranca: corregirlo después de cobrar significa anular y
         * volver a emitir, y quemar un número de factura por un dedazo.
         */
        $cliente = $this->resolverCliente();

        if ($cliente === false) {
            return;
        }

        /*
         * Un pago por cada forma que tenga monto. El efectivo va ÚLTIMO a
         * propósito: es el orden en que se lee el ticket, y el vuelto —que
         * solo sale de él— queda pegado abajo.
         */
        $pagos = [];

        if (! Dinero::esCero($this->tarjeta)) {
            $pagos[] = new PagoDeVenta(
                FormaPago::Tarjeta,
                Dinero::redondear($this->tarjeta),
                referencia: $this->referenciaLimpia($this->referenciaTarjeta),
            );
        }

        if (! Dinero::esCero($this->transferencia)) {
            $pagos[] = new PagoDeVenta(
                FormaPago::Transferencia,
                Dinero::redondear($this->transferencia),
                referencia: $this->referenciaLimpia($this->referenciaTransferencia),
            );
        }

        if (! Dinero::esCero($this->efectivo)) {
            $pagos[] = new PagoDeVenta(FormaPago::Efectivo, Dinero::redondear($this->efectivo));
        }

        try {
            $venta = app(CobrarVentaService::class)->cobrar(
                sesion: $sesion,
                cajero: $this->usuario(),
                lineas: $this->lineasDeDominio(),
                pagos: $pagos,
                idempotencyKey: $this->claveIdempotencia,
                cliente: $cliente,
            );

            $this->despuesDeCobrar($venta);
        } catch (GrupoOlympoException $e) {
            // Mensajes en español y accionables (§14). La excepción de dominio
            // ya trae el texto escrito para la cajera, no para el log.
            $this->avisar($e->getMessage());
        }
    }

    // ── Interno ───────────────────────────────────────────────────────────

    private function despuesDeCobrar(Venta $venta): void
    {
        $vuelto = $this->vuelto();

        $this->lineas = [];
        $this->cobrando = false;
        $this->formaPago = 'efectivo';
        $this->efectivo = '';
        $this->tarjeta = '';
        $this->transferencia = '';
        $this->referenciaTarjeta = '';
        $this->referenciaTransferencia = '';
        $this->conRtn = false;
        $this->tipoCliente = 'final';
        $this->quitarCliente();
        $this->cerrarModificadores();
        // El carrito guardado muere con la venta: ya se cobró.
        $this->persistirCarrito();
        // Clave nueva: la siguiente venta es otra operación.
        $this->claveIdempotencia = (string) Str::uuid();
        $this->limpiarBusqueda();

        Notification::make()
            ->title("Venta {$venta->numero} cobrada")
            ->body(Dinero::esCero($vuelto) ? 'Sin vuelto.' : 'Vuelto: '.Dinero::formatear($vuelto))
            ->success()
            ->actions([
                /*
                 * El ticket se imprime SIN salir de la pantalla: se carga en un
                 * marco oculto (ver el render hook del panel) y sale el diálogo
                 * de impresión. La cajera no pierde el punto de venta.
                 *
                 * NO se imprime automático al cobrar: hay ventas donde la
                 * clienta no quiere papel, y §14 dice que la impresión se
                 * prueba con la impresora real, no que se dispare a ciegas.
                 */
                Action::make('imprimir')
                    ->label('Imprimir ticket')
                    ->icon('heroicon-o-printer')
                    ->dispatch('imprimir-documento', ['url' => route('venta.ticket', $venta)]),
            ])
            ->persistent()
            ->send();
    }

    /**
     * @return array<int, LineaDeVenta>
     */
    private function lineasDeDominio(): array
    {
        $dominio = [];

        foreach ($this->lineas as $linea) {
            /** @var array<int, array<string, mixed>> $extras */
            $extras = $linea['modificadores'] ?? [];

            /*
             * `grupo_id` se queda afuera: es estado de la pantalla, no del
             * dominio. LineaDeVenta declara exactamente estas tres claves y la
             * forma la verifica PHPStan, así que mandar de más no compila.
             */
            $modificadores = [];

            foreach ($extras as $extra) {
                $modificadores[] = [
                    'modificador_id' => (int) $extra['modificador_id'],
                    'nombre'         => (string) $extra['nombre'],
                    'precio_extra'   => (string) $extra['precio_extra'],
                ];
            }

            $dominio[] = new LineaDeVenta(
                varianteId: (int) $linea['variante_id'],
                descripcion: (string) $linea['descripcion'],
                cantidad: (string) $linea['cantidad'],
                precioUnitario: (string) $linea['precio'],
                tasaIsv: (string) $linea['tasa'],
                costoUnitario: (string) $linea['costo'],
                modificadores: $modificadores,
            );
        }

        return $dominio;
    }

    private function porCodigoExacto(string $texto): ?Variante
    {
        $codigo = CodigoBarra::normalizar($texto);

        $porBarra = CodigoBarra::query()->where('codigo', $codigo)->first();

        if ($porBarra instanceof CodigoBarra) {
            return $porBarra->variante;
        }

        return Variante::query()->activas()->where('sku', $texto)->first();
    }

    /**
     * Vuelca el carrito a la base para que sobreviva a una recarga (§8.4).
     *
     * Se llama desde CADA mutador. Si mañana aparece otra forma de tocar el
     * carrito, tiene que llamarlo también: un carrito que se persiste a
     * medias es peor que uno que no se persiste, porque la cajera confía.
     *
     * Con el carrito vacío el servicio borra la fila: no queda basura de
     * ventas abandonadas colgando del turno.
     */
    private function persistirCarrito(): void
    {
        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            return;
        }

        app(CarritoService::class)->guardar($sesion, $this->usuario(), $this->lineas);
    }

    /**
     * Una referencia en blanco es null, no cadena vacía: en el ticket y en el
     * reporte, "" y "sin referencia" tienen que verse igual.
     */
    private function referenciaLimpia(string $valor): ?string
    {
        $limpia = trim($valor);

        return $limpia === '' ? null : $limpia;
    }

    private function limpiarBusqueda(): void
    {
        $this->busqueda = '';

        /*
         * El input NO está atado con wire:model (es diferido y le peleaba al
         * lector de códigos), así que el servidor no puede vaciarlo solo.
         * Este evento lo limpia y le devuelve el foco: la cajera escanea el
         * siguiente producto sin tocar nada.
         */
        $this->dispatch('buscador-limpio');
    }

    private function avisar(string $mensaje): void
    {
        Notification::make()->title($mensaje)->danger()->send();
    }

    private function tienda(): Tienda
    {
        return Tienda::query()->activas()->firstOrFail();
    }

    private function usuario(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
