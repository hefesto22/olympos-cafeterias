<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Domain\ValueObjects\CodigoBarras;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoCajaSesion;
use App\Enums\FormaPago;
use App\Enums\ModoVenta;
use App\Models\Caja;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\CodigoBarra;
use App\Models\CuentaEnEspera;
use App\Models\Existencia;
use App\Models\GrupoModificador;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Models\VarianteComponente;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Caja\CerrarCajaService;
use App\Services\Venta\CalculadoraDeVenta;
use App\Services\Venta\CarritoService;
use App\Services\Venta\CobrarVentaService;
use App\Services\Venta\CuentasEnEsperaService;
use App\Support\BuscarPorPalabras;
use App\Support\Cantidad;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use App\Support\LineasDeCarrito;
use App\Support\Mayusculas;
use App\Support\Negocio;
use App\Support\Permisos;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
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

    /**
     * A todo lo ancho (14-oct-2026): con el ancho máximo del panel, en una
     * laptop de 1366 px el carrito quedaba en una columna angosta y los
     * nombres se cortaban.
     */
    protected Width|string|null $maxContentWidth = Width::Full;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    public string $busqueda = '';

    /** @var array<int, array<string, mixed>> */
    public array $lineas = [];

    /**
     * La línea que tocó el último escaneo (14-oct-2026): se resalta y se
     * trae a la vista. Si la cajera escanea la tercera Coca, tiene que ver
     * que subió la línea de la Coca, no adivinarlo en una lista de veinte.
     */
    public ?int $resaltada = null;

    /** Cuenta los escaneos: cambia la clave de la fila para volver a enfocarla. */
    public int $toques = 0;

    /**
     * Cantidad escrita ANTES del producto: `3*` y después el escaneo, o
     * `1.5*` y después el frijol (13-oct-2026). Es la forma de cobrar tres
     * Cocas sin escanear tres veces, y una libra y media sin balanza.
     *
     * Se consume con el siguiente producto que se agregue; Esc la cancela.
     */
    public ?string $cantidadPendiente = null;

    /**
     * `factura` o `recibo`. Solo se pregunta en una tienda con factura a
     * pedido (13-oct-2026); en las demás manda la configuración del CAI.
     */
    public string $documento = 'factura';

    /**
     * Producto cuyas presentaciones se están eligiendo. Null = ninguno.
     *
     * Un producto con una sola variante se agrega de una; con varias, hay que
     * elegir. Obligar a buscar por nombre en cada venta es exactamente lo que
     * §14 manda evitar.
     */
    public ?int $eligiendo = null;

    /**
     * Las presentaciones que comparten el código recién escaneado (5-dic-2026).
     *
     * "Es un solo producto con sus presentaciones, no hay necesidad de un
     * código de barras para cada una": la libra, la arroba y el quintal de
     * frijol llevan el código de la libra. Al escanearlo la caja pregunta
     * cuál, con la principal marcada: Enter la agrega, ↑ ↓ o el número
     * eligen otra. Cobrar una libra cuando la clienta se lleva el quintal es
     * plata perdida; preguntar cuesta una tecla.
     *
     * @var array{producto: string, codigo: string, opciones: list<array{id: int, nombre: string, precio: string, contenido: string|null}>}|null
     */
    public ?array $presentaciones = null;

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
     * La cuenta en espera que se retomó y está en pantalla (15-dic-2026).
     * Null = una venta como cualquier otra.
     */
    public ?string $cuentaNombre = null;

    /** Desde cuándo junta cosas esa cuenta (ISO 8601). */
    public ?string $cuentaDesde = null;

    /** El cuadro «¿A nombre de quién?» abierto. */
    public bool $poniendoEnEspera = false;

    public string $nombreDeCuenta = '';

    /**
     * Las formas que la cajera puede elegir en el cobro.
     *
     * `mixto` NO es una forma de pago: es la señal de que hay más de una. Lo
     * que se guarda en la venta son los pagos concretos, uno por línea (§8.4).
     */
    public const TEXTO_CREDITO = 'Al crédito: el nombre completo de quien se lleva el fiado. La identidad es opcional.';

    public const FORMAS = [
        'efectivo'      => 'Efectivo',
        'tarjeta'       => 'Tarjeta',
        'sin_contacto'  => 'Sin contacto',
        'transferencia' => 'Transferencia',
        // 5-dic-2026: fiado. 16-dic-2026: basta el nombre, la identidad es opcional.
        'credito' => 'Crédito',
        'mixto'   => 'Mixto',
    ];

    /**
     * Las que se pueden combinar en un pago mixto (5-dic-2026): al tocar
     * Mixto, la cajera elige cuáles y solo esas piden monto.
     */
    public const COMBINABLES = [
        'efectivo'      => 'Efectivo',
        'tarjeta'       => 'Tarjeta',
        'sin_contacto'  => 'Sin contacto',
        'transferencia' => 'Transferencia',
        // Parte en efectivo y el resto fiado (5-dic-2026).
        'credito' => 'Crédito',
    ];

    public string $formaPago = 'efectivo';

    public string $efectivo = '';

    public string $tarjeta = '';

    public string $sinContacto = '';

    public string $transferencia = '';

    /** Lo que se fía (5-dic-2026). */
    public string $credito = '';

    /**
     * Formas elegidas para el pago mixto. Sin referencias de tarjeta ni de
     * transferencia (5-dic-2026): no se usaban y estorbaban en el cobro.
     *
     * @var list<string>
     */
    public array $mixtas = [];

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

    /** Identidad (DNI) cuando la clienta no tiene RTN (5-dic-2026). */
    public string $clienteDni = '';

    /**
     * Coincidencias mientras teclea. La cajera elige de la lista en vez de
     * volver a dictar catorce dígitos.
     *
     * @var array<int, array{id: int, nombre: string, rtn: string|null}>
     */
    public array $clientesSugeridos = [];

    public string $errorCliente = '';

    public ?int $sesionId = null;

    /**
     * Arranca VACÍO (5-dic-2026). Venía en 500 y se abría con un clic sin
     * contar: si ese día el cajón tenía otra cosa, el arqueo de la noche
     * salía con un faltante o un sobrante que nunca existió.
     */
    public string $montoApertura = '';

    /** La caja que se va a abrir (5-dic-2026). */
    public ?int $cajaId = null;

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
    public function getSubheading(): string|Htmlable|null
    {
        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            return null;
        }

        /*
         * Un turno que viene de un día anterior no bloquea: las ventas ya
         * salen con la fecha de hoy (14-oct-2026). Pero el arqueo junta todo
         * lo del turno, así que se avisa en ámbar para que lo cierren.
         */
        $aviso = DiaDeCaja::turnoViejo($sesion)
            ? ' <span class="text-gray-400">·</span> <span class="font-medium text-warning-700 dark:text-warning-400">'
                .'abierto desde el '.e($sesion->abierta_en->format('d/m/Y H:i')).': cerralo al terminar el día</span>'
            : ' <span class="text-gray-400">·</span> desde las '.e($sesion->abierta_en->format('H:i'));

        return new HtmlString(
            '<span class="inline-flex items-center gap-1.5 font-medium text-success-700 dark:text-success-400">'
            .'<span class="size-2 rounded-full bg-success-500"></span>'.e($sesion->caja->nombre).' abierta</span>'
            .' <span class="text-gray-400">·</span> '.e($sesion->usuario->name)
            .' <span class="text-gray-400">·</span> fondo '.e(Dinero::formatear($sesion->monto_apertura))
            .$aviso
        );
    }

    public function mount(): void
    {
        $this->claveIdempotencia = (string) Str::uuid();
        // Cada quien cobra en SU turno (5-dic-2026): el de otra persona no se toca.
        $this->sesionId = app(AbrirCajaService::class)->abiertaDe($this->tienda(), $this->usuario())?->id;
        $this->cajaId = $this->unicaCajaLibre();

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

        // La cuenta en espera que se había retomado vuelve con su nombre.
        $cuenta = app(CarritoService::class)->cuentaEnPantalla($sesion);

        if ($cuenta !== null && $this->lineas !== []) {
            $this->cuentaNombre = $cuenta['nombre'];
            $this->cuentaDesde = $cuenta['desde']->toIso8601String();
        }
    }

    // ── Caja ──────────────────────────────────────────────────────────────

    /**
     * El fondo se escribe siempre: cero vale, pero hay que escribirlo.
     * Se aceptan "L 1,250.50" y "1250.5": la cajera copia lo que contó.
     */
    public function abrirCaja(): void
    {
        $this->montoApertura = self::limpiarMonto($this->montoApertura);

        $this->validate(
            ['montoApertura' => ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/']],
            [
                'montoApertura.required' => 'Escribí con cuánto efectivo abrís la caja. Si no hay nada en el cajón, escribí 0.',
                'montoApertura.regex'    => 'Escribí solo el monto, sin letras. Ejemplo: 500 o 1250.50',
            ],
        );

        // Sin elección (la pantalla abrió con la caja ocupada, o una sola caja): la primera libre.
        if ($this->cajaId === null) {
            $this->cajasMemo = null;
            $this->cajaId = $this->unicaCajaLibre();
        }

        $caja = $this->cajaElegida();

        if (! $caja instanceof Caja) {
            $this->addError('cajaId', 'Elegí la caja que vas a abrir.');

            return;
        }

        try {
            $sesion = app(AbrirCajaService::class)->abrir(
                $this->tienda(),
                $this->usuario(),
                Dinero::redondear($this->montoApertura),
                caja: $caja,
            );

            $this->sesionId = $sesion->id;
            $this->sesionMemo = $sesion;
            $this->montoApertura = '';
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
            /*
             * 5-dic-2026: el arqueo es una pantalla propia, con el mismo
             * diseño que el cobro y un conteo por billete opcional. Sigue
             * siendo A CIEGAS: no muestra ni insinúa el esperado.
             */
            Action::make('cerrarCaja')
                ->label('Cerrar caja')
                ->icon('heroicon-o-lock-closed')
                ->color('gray')
                ->visible(fn (): bool => $this->sesion() instanceof CajaSesion)
                ->action(fn () => $this->abrirCierre()),
        ];
    }

    public bool $cerrando = false;

    public string $montoContado = '';

    public string $notasCierre = '';

    public function abrirCierre(): void
    {
        if (! $this->sesion() instanceof CajaSesion) {
            return;
        }

        $this->cobrando = false;
        $this->eligiendo = null;
        $this->cerrarModificadores();
        $this->montoContado = '';
        $this->notasCierre = '';
        $this->resetErrorBag('montoContado');
        $this->cerrando = true;
    }

    public function cancelarCierre(): void
    {
        $this->cerrando = false;
    }

    /**
     * Lo que se contó, obligatorio: cero vale, pero se escribe.
     */
    public function confirmarCierre(): void
    {
        $this->montoContado = self::limpiarMonto($this->montoContado);

        $this->validate(
            ['montoContado' => ['required', 'regex:/^\d{1,9}(\.\d{1,2})?$/']],
            [
                'montoContado.required' => 'Escribí cuánto efectivo hay en el cajón. Si no hay nada, escribí 0.',
                'montoContado.regex'    => 'Escribí solo el monto, sin letras. Ejemplo: 2500 o 2500.50',
            ],
        );

        $notas = trim($this->notasCierre);
        $this->cerrarCaja($this->montoContado, $notas === '' ? null : $notas);

        if ($this->sesionId === null) {
            $this->cerrando = false;
            $this->montoContado = '';
            $this->notasCierre = '';
        }
    }

    /**
     * "L 1,250.5" → "1250.5": la cajera copia lo que contó como le sale.
     */
    private static function limpiarMonto(string $valor): string
    {
        $sinMoneda = preg_replace('/^\s*L\.?\s*/i', '', $valor) ?? $valor;

        return str_replace([',', ' '], '', trim($sinMoneda));
    }

    public function cerrarCaja(string $montoContado, ?string $notas = null): void
    {
        $teniaTurno = $this->sesionId !== null;
        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            // La pantalla quedó abierta y el turno se cerró solo a las 11:59.
            if ($teniaTurno) {
                $this->avisar('Este turno ya se cerró solo a las 11:59 p. m. Contalo en Cortes de caja.');
            }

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
            'devuelto'   => Dinero::redondear($cerrada->total_devuelto),
            'tarjeta'    => Dinero::redondear($cerrada->total_tarjeta),
            'esperado'   => $cerrada->efectivoEsperado(),
            'contado'    => Dinero::redondear($cerrada->monto_contado ?? '0'),
            'diferencia' => Dinero::redondear($cerrada->diferencia ?? '0'),
        ];

        // La pantalla vuelve sola al estado "sin caja": no hay turno, no se
        // cobra. El arqueo queda arriba hasta que abra el siguiente, y la
        // caja que se ofrece abrir es la misma que se acaba de cerrar.
        $this->sesionId = null;
        $this->sesionMemo = null;
        $this->cajaId = $cerrada->caja_id;
        $this->cajasMemo = null;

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

        $sesion = $this->sesionMemo ??= CajaSesion::find($this->sesionId);

        /*
         * La pantalla puede haber quedado abierta toda la noche: si el turno
         * se cerró solo a las 11:59 p. m. (4-dic-2026), ya no se le cobra.
         * La pantalla vuelve a "Abrí la caja" en el siguiente render.
         */
        if (! $sesion instanceof CajaSesion || ! $sesion->estaAbierta()) {
            $this->sesionId = null;
            $this->sesionMemo = null;

            return null;
        }

        return $sesion;
    }

    /**
     * Turnos de esta tienda que se cerraron solos y falta contar
     * (4-dic-2026): se avisan al abrir la caja de la mañana.
     *
     * @return array<int, array{id: int, dia: string, caja: string}>
     */
    public function turnosPorRevisar(): array
    {
        // Los suyos; quien revisa cierres (la dueña) ve los de todas las cajas.
        $todos = $this->usuario()->can(Permisos::revisarCaja());

        return CajaSesion::query()
            ->with('caja:id,nombre')
            ->where('tienda_id', $this->tienda()->id)
            ->when(! $todos, fn ($q) => $q->where('usuario_id', $this->usuario()->id))
            ->porRevisar()
            ->orderBy('id')
            ->get(['id', 'caja_id', 'fecha_operacion'])
            ->map(fn (CajaSesion $s): array => [
                'id'   => $s->id,
                'dia'  => $s->fecha_operacion->format('d/m/Y'),
                'caja' => $s->caja->nombre,
            ])
            ->all();
    }

    /**
     * Las cajas de la tienda y quién tiene abierta cada una (5-dic-2026).
     *
     * @return array<int, array{id: int, nombre: string, turno: int|null, ocupada: string|null}>
     */
    public function cajasDeLaTienda(): array
    {
        return $this->cajasMemo ??= Caja::query()
            ->with('turnoAbierto.usuario:id,name')
            ->where('tienda_id', $this->tienda()->id)
            ->activas()
            ->orderBy('id')
            ->get()
            ->map(fn (Caja $c): array => [
                'id'      => $c->id,
                'nombre'  => $c->nombre,
                'turno'   => $c->turnoAbierto?->id,
                'ocupada' => $c->turnoAbierto instanceof CajaSesion
                    ? $c->turnoAbierto->usuario->name.' desde las '.$c->turnoAbierto->abierta_en->format('H:i')
                    : null,
            ])
            ->values()
            ->all();
    }

    /** @var array<int, array{id: int, nombre: string, turno: int|null, ocupada: string|null}>|null */
    private ?array $cajasMemo = null;

    public function elegirCaja(int $cajaId): void
    {
        foreach ($this->cajasDeLaTienda() as $caja) {
            if ($caja['id'] === $cajaId && $caja['ocupada'] === null) {
                $this->cajaId = $cajaId;
                $this->resetErrorBag('cajaId');
            }
        }
    }

    /**
     * Si queda UNA sola caja libre, se elige sola. Con varias, la cajera
     * elige (5-dic-2026): abrir la caja equivocada es responder por un cajón
     * que no es el suyo.
     */
    private function unicaCajaLibre(): ?int
    {
        $libres = array_values(array_filter($this->cajasDeLaTienda(), fn (array $c): bool => $c['ocupada'] === null));

        return count($libres) === 1 ? $libres[0]['id'] : null;
    }

    /**
     * Con cuánto abrió, qué entró y cuánto DEBE haber en el cajón, para la
     * pantalla de cierre (5-dic-2026).
     *
     * @return array{fondo: string, efectivo: string, tarjeta: string, sin_contacto: string, transferencia: string, devuelto: string, esperado: string}|null
     */
    public function resumenDelTurno(): ?array
    {
        $sesion = $this->sesion();

        return $sesion instanceof CajaSesion ? app(CerrarCajaService::class)->resumen($sesion) : null;
    }

    public function puedeAdministrarCajas(): bool
    {
        return $this->usuario()->can(Permisos::revisarCaja());
    }

    private function cajaElegida(): ?Caja
    {
        if ($this->cajaId === null) {
            return null;
        }

        return Caja::query()
            ->where('tienda_id', $this->tienda()->id)
            ->activas()
            ->find($this->cajaId);
    }

    /**
     * Lo que se contó en el último cierre (5-dic-2026). Si nadie retiró el
     * efectivo, es lo que hay en el cajón al abrir. Un turno por revisar no
     * cuenta: todavía nadie contó, y mostrar su esperado rompería el cierre
     * a ciegas (§8.4).
     *
     * @return array{monto: string, turno: int, dia: string}|null
     */
    public function ultimoContado(): ?array
    {
        if ($this->cajaId === null) {
            return null;
        }

        // El cajón es de la caja: lo que quedó es lo del último cierre DE ESA caja.
        $ultima = CajaSesion::query()
            ->where('tienda_id', $this->tienda()->id)
            ->where('caja_id', $this->cajaId)
            ->where('estado', EstadoCajaSesion::Cerrada->value)
            ->whereNotNull('monto_contado')
            ->latest('cerrada_en')
            ->first(['id', 'fecha_operacion', 'monto_contado']);

        if (! $ultima instanceof CajaSesion) {
            return null;
        }

        return [
            'monto' => Dinero::redondear($ultima->monto_contado ?? '0'),
            'turno' => $ultima->id,
            'dia'   => $ultima->fecha_operacion->format('d/m/Y'),
        ];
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

        /*
         * `3*` o `1.5*` adelante: es la cantidad del producto que viene. Puede
         * llegar sola (la cajera escribe 3* y Enter, después escanea) o pegada
         * al código (escribe 3* y el lector completa el resto en el mismo
         * input). Las dos formas terminan igual.
         */
        if (preg_match('/^\s*([0-9]+(?:[.,][0-9]+)?)\s*\*\s*(.*)$/u', $texto, $partes) === 1) {
            $cantidad = Cantidad::leer($partes[1]);

            if ($cantidad === null) {
                $this->avisar("La cantidad «{$partes[1]}» no sirve: tiene que ser mayor que cero. Ejemplo: 3* o 1.5*");
                $this->limpiarBusqueda();

                return;
            }

            $this->cantidadPendiente = $cantidad;
            $texto = trim($partes[2]);

            if ($texto === '') {
                $this->limpiarBusqueda();

                return;
            }
        }

        $variante = $this->porCodigoExacto($texto);

        // 14-dic-2026: el paquete que solo se compra no sale en caja. Si la
        // clienta lo trae entero, su código vende lo que trae, en unidades.
        if ($variante instanceof Variante && ! $variante->se_vende) {
            $base = $variante->base;

            if (! $base instanceof Variante || ! $base->activo || ! $base->se_vende) {
                $this->avisar("«{$variante->producto->nombre} {$variante->nombre_variante}» solo se compra: no se vende en caja.");
                $this->limpiarBusqueda();

                return;
            }

            $this->cantidadPendiente = Dinero::multiplicar($this->cantidadPendiente ?? '1', $variante->factor_base);
            $this->agregar($base->id);

            return;
        }

        if ($variante instanceof Variante) {
            $codigo = CodigoBarras::pareceCodigo($texto) ? CodigoBarra::normalizar($texto) : null;

            if ($codigo !== null && $this->preguntarPresentacion($variante, $codigo)) {
                return;
            }

            $this->agregar($variante->id, $codigo);

            return;
        }

        if ($this->modoEscaner()) {
            $this->buscarEnModoEscaner($texto);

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
     * ¿La caja de esta tienda cobra escaneando? (`tiendas.modo_venta`)
     *
     * No pregunta por el rubro (§1.1): una perfumería también escanea.
     */
    public function modoEscaner(): bool
    {
        return $this->tienda()->modo_venta === ModoVenta::Escaner;
    }

    /**
     * Lo que se busca por NOMBRE en modo escáner, como lista corta.
     *
     * En una abarrotería con 3,000 productos no se dibuja ninguna cuadrícula
     * (§1.5): la cajera escribe dos letras y ve a lo sumo doce coincidencias.
     * Cada palabra tiene que aparecer en el nombre del producto o de la
     * presentación —«frijol rojo» encuentra «Frijol Rojo de Seda»—, sin
     * tildes ni plural, y el SKU se busca por prefijo.
     *
     * Una sola query con join: el camino caliente no lleva N+1 (§12).
     *
     * @return array<int, array{id: int, nombre: string, codigo: string|null, precio: string, unidad: string, fraccion: bool, empaque: bool}>
     */
    public function resultados(): array
    {
        $filtro = trim($this->busqueda);

        if (mb_strlen($filtro) < 2) {
            return [];
        }

        $variantes = Variante::query()
            ->select('variantes.*')
            ->join('productos', 'productos.id', '=', 'variantes.producto_id')
            ->where('variantes.activo', true)
            ->where('variantes.se_vende', true)
            ->where('productos.activo', true)
            ->whereNull('productos.deleted_at')
            ->where(function ($consulta) use ($filtro): void {
                // Sin tildes y sin plural: «frijoles» encuentra el frijol
                // (14-oct-2026). Ver BuscarPorPalabras.
                $consulta->where(function ($porNombre) use ($filtro): void {
                    BuscarPorPalabras::aplicar($porNombre, ['productos.nombre', 'variantes.nombre_variante'], $filtro);
                })->orWhere('variantes.sku', 'ilike', "{$filtro}%");
            })
            ->with(['producto:id,nombre,unidad_id', 'producto.unidad:id,abreviatura,permite_fraccion', 'codigoPrincipal:id,variante_id,codigo'])
            ->orderBy('productos.nombre')
            ->orderBy('variantes.precio_venta')
            ->limit(12)
            ->get();

        $salida = [];

        foreach ($variantes as $variante) {
            $salida[] = [
                'id'     => (int) $variante->id,
                'nombre' => trim($variante->producto->nombre.' '.($variante->nombre_variante ?? '')),
                'codigo' => $variante->codigoPrincipal?->codigo,
                'precio' => (string) $variante->precio_venta,
                'unidad' => (string) ($variante->producto->unidad->abreviatura ?? ''),
                // El quintal no se parte: se vende entero (5-dic-2026).
                'fraccion' => $variante->variante_base_id === null && (bool) ($variante->producto->unidad->permite_fraccion ?? false),
                'empaque'  => $variante->variante_base_id !== null,
            ];
        }

        return $salida;
    }

    /**
     * Enter sin coincidencia exacta, en modo escáner.
     *
     *   · Parece un código de barras (solo dígitos, largo de EAN) → no está
     *     registrado: se avisa y se limpia el input para el siguiente escaneo
     *     (§9.F5). Dejarlo escrito haría que el próximo disparo del lector se
     *     pegue detrás y no se encuentre tampoco.
     *   · Es texto → queda como búsqueda; con una sola coincidencia se agrega.
     */
    private function buscarEnModoEscaner(string $texto): void
    {
        if (CodigoBarras::pareceCodigo($texto)) {
            // 14-dic-2026: el código del fardo lleva adentro el de la unidad.
            // Si la unidad está, se dice de qué es: la cajera no se queda adivinando.
            $deLaUnidad = CodigoBarras::unidadDelEmpaque($texto);
            $unidad = $deLaUnidad !== null ? $this->porCodigoExacto($deLaUnidad) : null;

            $this->avisar($unidad instanceof Variante
                ? "El código {$texto} es de un empaque de «{$unidad->producto->nombre}» que todavía no tiene código. Vendé las unidades, o buscalo por nombre y elegí el empaque. Al recibirlo en una entrada, el código se le pone solo."
                : "El código {$texto} no está registrado. Buscá el producto por nombre o cargale el código en Catálogo → Productos.");
            $this->limpiarBusqueda();

            return;
        }

        $this->busqueda = $texto;
        $resultados = $this->resultados();

        if (count($resultados) === 1) {
            $this->agregar($resultados[0]['id']);
        }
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
                'variantes' => fn ($q) => $q->where('activo', true)->where('se_vende', true)->orderBy('precio_venta'),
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
            ->where('se_vende', true)
            ->where('producto_id', $productoId)
            ->get(['id']);

        if ($variantes->count() === 1) {
            $this->agregar((int) $variantes->first()->id);

            return;
        }

        $this->eligiendo = $this->eligiendo === $productoId ? null : $productoId;
    }

    /**
     * Si el código es de una presentación principal y tiene empaques activos
     * SIN código propio, abre el selector y devuelve true. El fardo con su
     * propio código de fábrica no pregunta: entra directo.
     */
    private function preguntarPresentacion(Variante $principal, string $codigo): bool
    {
        // Lo que solo se compra no se ofrece en caja (14-dic-2026).
        $empaques = $principal->empaquesSinCodigoPropio()->filter(static fn (Variante $v): bool => $v->se_vende)->values();

        if ($empaques->isEmpty()) {
            return false;
        }

        $principal->loadMissing(['producto:id,nombre,unidad_id', 'producto.unidad:id,nombre,abreviatura,permite_fraccion']);
        $opciones = [];

        foreach ([$principal, ...$empaques->all()] as $variante) {
            $variante->setRelation('producto', $principal->producto);

            $opciones[] = [
                'id'        => (int) $variante->id,
                'nombre'    => $variante->nombre_variante ?? 'Única',
                'precio'    => (string) $variante->precio_venta,
                'contenido' => $variante->contenidoEnTexto(),
            ];
        }

        $this->presentaciones = [
            'producto' => $principal->producto->nombre,
            'codigo'   => $codigo,
            'opciones' => $opciones,
        ];

        $this->limpiarBusqueda();

        return true;
    }

    /**
     * La cajera eligió la presentación (Enter, número o clic).
     *
     * `$siguiente` es un código que llegó mientras el selector estaba
     * abierto: la cajera escaneó el próximo producto sin elegir. Se queda la
     * marcada —la que se ve resaltada— y el código nuevo se procesa enseguida,
     * para que ningún escaneo se pierda.
     */
    public function elegirPresentacion(int $indice, string $siguiente = ''): void
    {
        $elegida = $this->presentaciones['opciones'][$indice] ?? null;
        $codigo = $this->presentaciones['codigo'] ?? null;
        $this->presentaciones = null;

        if ($elegida === null) {
            return;
        }

        $this->agregar($elegida['id'], $codigo);

        if (trim($siguiente) !== '') {
            $this->buscar($siguiente);
        }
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
        if ($this->presentaciones !== null) {
            $this->presentaciones = null;
            $this->cantidadPendiente = null;
            $this->dispatch('buscador-limpio');

            return;
        }

        if ($this->cerrando) {
            $this->cerrando = false;

            return;
        }

        if ($this->poniendoEnEspera) {
            $this->cancelarEspera();

            return;
        }

        if ($this->modificando !== null) {
            $this->cerrarModificadores();

            return;
        }

        if ($this->eligiendo !== null) {
            $this->eligiendo = null;

            return;
        }

        if ($this->cantidadPendiente !== null && ! $this->cobrando) {
            $this->cantidadPendiente = null;

            return;
        }

        // Modo escáner: la lista de resultados flota sobre el carrito. Esc la
        // cierra antes que nada más, como cualquier desplegable.
        if ($this->busqueda !== '' && ! $this->cobrando && $this->modoEscaner()) {
            $this->limpiarBusqueda();

            return;
        }

        $this->cobrando = false;
    }

    public function agregar(int $varianteId, ?string $codigoUsado = null): void
    {
        $variante = Variante::with(['producto:id,nombre,unidad_id', 'producto.unidad:id,abreviatura,permite_fraccion'])
            ->find($varianteId);

        if (! $variante instanceof Variante) {
            return;
        }

        $cantidad = $this->cantidadPendiente ?? '1';
        $this->cantidadPendiente = null;

        // 14-dic-2026: el producto registrado sin costo espera su primera
        // entrada para tener precio. En el súper no se regala nada.
        if ($this->modoEscaner() && Dinero::comparar((string) $variante->precio_venta, '0') <= 0) {
            $this->avisar("«{$variante->producto->nombre}» todavía no tiene precio. Recibilo en una entrada o ponele precio en Productos.");
            $this->limpiarBusqueda();

            return;
        }

        // 14-dic-2026: el combo sin uno de sus productos no se arma.
        $falta = $this->faltaParaElCombo($variante, $cantidad);

        if ($falta !== null) {
            $this->avisar($falta);
            $this->limpiarBusqueda();

            return;
        }

        $this->limpiarBusqueda();
        $this->eligiendo = null;
        $antes = $this->lineas;

        /*
         * El quintal y la arroba se venden enteros y su precio es por bulto,
         * no "la libra" (5-dic-2026): la unidad del producto es de la libra.
         */
        $esEmpaque = $variante->variante_base_id !== null;
        $fraccion = ! $esEmpaque && (bool) ($variante->producto->unidad->permite_fraccion ?? false);

        /*
         * 1.5 de una Coca no existe. Solo la unidad de medida decide si un
         * producto se parte (13-oct-2026): la libra sí, la unidad no.
         */
        if (! $fraccion && Cantidad::tieneDecimales($cantidad)) {
            $this->avisar("«{$variante->producto->nombre}» se vende por unidad entera: no acepta ".Cantidad::formatear($cantidad).'.');

            return;
        }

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
                    Dinero::sumar($linea['cantidad'], $cantidad),
                    3
                );

                if ($this->excedeExistencia($i, $antes)) {
                    return;
                }

                $this->resaltar($i);
                $this->persistirCarrito();

                return;
            }
        }

        $this->lineas[] = [
            'variante_id'   => $variante->id,
            'descripcion'   => trim($variante->producto->nombre.' '.($variante->nombre_variante ?? '')),
            'cantidad'      => Dinero::redondear($cantidad, 3),
            'precio'        => (string) $variante->precio_venta,
            'tasa'          => (string) $variante->tasa_isv,
            'costo'         => (string) $variante->costo,
            'modificadores' => [],
            // Para mostrar «1.5 lb» y dejar escribir decimales en la línea.
            'unidad'   => $esEmpaque ? '' : (string) ($variante->producto->unidad->abreviatura ?? ''),
            'fraccion' => $fraccion,
            // Cuál de los códigos escaneó: sirve para auditar faltantes (§8.4).
            'codigo' => $codigoUsado,
        ];

        if ($this->excedeExistencia(count($this->lineas) - 1, $antes)) {
            return;
        }

        $this->resaltar(count($this->lineas) - 1);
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

        $antes = $this->lineas;
        $this->lineas[$indice]['cantidad'] = Dinero::redondear($nueva, 3);

        if ($this->excedeExistencia($indice, $antes)) {
            return;
        }

        $this->persistirCarrito();
    }

    /**
     * La cajera escribió la cantidad en la línea: 1.5 lb de frijol, o 12
     * Cocas sin tocar el + doce veces.
     *
     * Un 0 quita la línea —es lo que quiso decir—; cualquier otra cosa que no
     * sea un número positivo se rechaza y la línea queda como estaba.
     */
    public function fijarCantidad(int $indice, string $texto): void
    {
        if (! isset($this->lineas[$indice])) {
            return;
        }

        if (preg_match('/^\s*0+([.,]0*)?\s*$/', $texto) === 1) {
            $this->quitar($indice);
            $this->dispatch('buscador-limpio');

            return;
        }

        $cantidad = Cantidad::leer($texto);

        if ($cantidad === null) {
            $this->avisar("«{$texto}» no es una cantidad. Escribí un número mayor que cero, por ejemplo 2 o 1.5.");

            return;
        }

        if (! ($this->lineas[$indice]['fraccion'] ?? false) && Cantidad::tieneDecimales($cantidad)) {
            $this->avisar("«{$this->lineas[$indice]['descripcion']}» se vende por unidad entera: no acepta ".Cantidad::formatear($cantidad).'.');

            return;
        }

        $antes = $this->lineas;
        $this->lineas[$indice]['cantidad'] = $cantidad;

        if ($this->excedeExistencia($indice, $antes)) {
            $this->dispatch('buscador-limpio');

            return;
        }

        $this->persistirCarrito();
        // De vuelta al buscador: el siguiente escaneo no puede caer en la línea.
        $this->dispatch('buscador-limpio');
    }

    public function quitar(int $indice): void
    {
        unset($this->lineas[$indice]);
        // array_values corre los índices: un modal abierto quedaría apuntando
        // a otra línea. Se cierra antes de que eso pase. Por lo mismo, se
        // apaga el resaltado.
        $this->lineas = array_values($this->lineas);
        $this->resaltada = null;
        $this->cerrarModificadores();
        $this->persistirCarrito();
    }

    public function vaciar(): void
    {
        $this->lineas = [];
        $this->resaltada = null;
        $this->cantidadPendiente = null;
        $this->cobrando = false;
        $this->cerrarModificadores();
        $this->limpiarBusqueda();
        $this->persistirCarrito();
    }

    // ── Cuentas en espera (15-dic-2026) ──────────────────────────────────

    /**
     * Las de la tienda, para la lista de la derecha. La más vieja primero:
     * es la que más tiempo lleva esperando.
     *
     * @return array<int, array{id: int, nombre: string, total: string, productos: int, desde: string}>
     */
    public function cuentasEnEspera(): array
    {
        if (! $this->sesion() instanceof CajaSesion) {
            return [];
        }

        return app(CuentasEnEsperaService::class)->de($this->tienda())
            ->map(fn (CuentaEnEspera $cuenta): array => [
                'id'        => $cuenta->id,
                'nombre'    => $cuenta->nombre,
                'total'     => Dinero::redondear($cuenta->total),
                'productos' => count($cuenta->lineas),
                'desde'     => self::desdeEnTexto($cuenta->desde),
            ])
            ->values()
            ->all();
    }

    /** «desde las 10:25 a. m.» hoy; «desde el 13/12» otro día. */
    public static function desdeEnTexto(Carbon $desde): string
    {
        return $desde->isToday()
            ? 'desde las '.$desde->format('g:i').' '.($desde->format('A') === 'AM' ? 'a. m.' : 'p. m.')
            : 'desde el '.$desde->format('d/m');
    }

    /**
     * F8. La cuenta retomada vuelve con su nombre sin preguntar; una venta
     * nueva pregunta a nombre de quién.
     */
    public function abrirEspera(): void
    {
        if ($this->cobrando || $this->lineas === []) {
            if ($this->lineas === []) {
                $this->avisar('No hay nada en pantalla para poner en espera.');
            }

            return;
        }

        if ($this->cuentaNombre !== null) {
            $this->ponerEnEspera($this->cuentaNombre);

            return;
        }

        $this->nombreDeCuenta = '';
        $this->poniendoEnEspera = true;
    }

    public function cancelarEspera(): void
    {
        $this->poniendoEnEspera = false;
        $this->nombreDeCuenta = '';
    }

    /**
     * Lo de la pantalla queda a nombre de alguien y la caja queda libre. Con
     * un nombre que ya está en la lista, se le agrega a esa cuenta.
     */
    public function ponerEnEspera(?string $nombre = null): void
    {
        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            return;
        }

        try {
            $cuenta = app(CuentasEnEsperaService::class)->poner(
                $sesion,
                $this->usuario(),
                $this->lineas,
                $nombre ?? $this->nombreDeCuenta,
                $this->cuentaDesde !== null ? Carbon::parse($this->cuentaDesde) : null,
            );
        } catch (GrupoOlympoException $e) {
            $this->avisar($e->getMessage());

            return;
        }

        $this->lineas = [];
        $this->resaltada = null;
        $this->cantidadPendiente = null;
        $this->cuentaNombre = null;
        $this->cuentaDesde = null;
        $this->cancelarEspera();
        $this->cerrarModificadores();
        $this->limpiarBusqueda();

        Notification::make()
            ->title("Cuenta de {$cuenta->nombre} en espera")
            ->body(Dinero::formatear($cuenta->total).'. Para seguirla, tocá su nombre en «Cuentas en espera».')
            ->success()
            ->send();
    }

    /** La cuenta pasa a la pantalla: se le agrega lo que traiga y se cobra con F2. */
    public function retomarCuenta(int $cuentaId): void
    {
        $sesion = $this->sesion();

        if (! $sesion instanceof CajaSesion) {
            return;
        }

        if ($this->lineas !== []) {
            $this->avisar('Primero cobrá o poné en espera (F8) lo que está en pantalla.');

            return;
        }

        try {
            $cuenta = app(CuentasEnEsperaService::class)->retomar($sesion, $this->usuario(), $cuentaId);
        } catch (GrupoOlympoException $e) {
            $this->avisar($e->getMessage());

            return;
        }

        if ($cuenta === null) {
            $this->avisar('Esa cuenta ya no está: la tomó otra caja o ya se cobró.');

            return;
        }

        if ($cuenta['lineas'] === []) {
            $this->avisar("Los productos de la cuenta de {$cuenta['nombre']} ya no se venden.");

            return;
        }

        $this->lineas = $cuenta['lineas'];
        $this->cuentaNombre = $cuenta['nombre'];
        $this->cuentaDesde = $cuenta['desde']->toIso8601String();
        $this->resaltada = null;
        $this->limpiarBusqueda();
    }

    /** La clienta no volvió: se borra de la lista (queda en la bitácora). */
    public function descartarCuenta(int $cuentaId): void
    {
        if (! app(CuentasEnEsperaService::class)->descartar($this->tienda(), $this->usuario(), $cuentaId)) {
            $this->avisar('Esa cuenta ya no está: la tomó otra caja o ya se cobró.');

            return;
        }

        Notification::make()->title('Cuenta borrada')->success()->send();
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
        if (! in_array($tipo, ['final', 'rtn', 'dni'], true)) {
            return;
        }

        // 5-dic-2026: una factura grande no sale a consumidor final.
        if ($tipo === 'final' && $this->exigeIdentificacion()) {
            $this->errorCliente = $this->textoIdentificacion();

            return;
        }

        // 5-dic-2026: lo fiado tampoco: se le fía a alguien con nombre.
        if ($tipo === 'final' && $this->usaCredito()) {
            $this->errorCliente = self::TEXTO_CREDITO;

            return;
        }

        $this->tipoCliente = $tipo;
        $this->conRtn = $tipo !== 'final';
        $this->errorCliente = '';

        /*
         * Quien da su RTN o su identidad quiere un documento a su nombre:
         * factura. Salvo cuando la identidad se pide para fiar: eso no es
         * pedir factura.
         */
        if ($tipo !== 'final' && ! $this->usaCredito()) {
            $this->documento = 'factura';
        }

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
        $this->clienteDni = '';
        $this->clientesSugeridos = [];
        $this->errorCliente = '';
    }

    /**
     * Con la identidad completa, si ya es cliente se trae su nombre y su
     * saldo (5-dic-2026): al que vuelve a fiar no se le pregunta el nombre
     * otra vez, y la cajera ve cuánto debe antes de fiarle más.
     */
    public function buscarPorDni(?string $texto = null): void
    {
        $dni = Cliente::normalizarDni($texto);
        $this->errorCliente = '';

        if (! Cliente::dniEsValido($dni)) {
            $this->clienteId = null;

            return;
        }

        $cliente = Cliente::query()->activos()->where('dni', $dni)->first();

        if (! $cliente instanceof Cliente) {
            $this->clienteId = null;

            return;
        }

        $this->clienteId = $cliente->id;
        $this->clienteNombre = $cliente->nombre;
    }

    /**
     * Fiado con solo el nombre (16-dic-2026): al salir del campo, si ya tiene
     * cuenta se le reconoce por el nombre y se ve cuánto debe. Con identidad
     * escrita manda buscarPorDni.
     */
    public function buscarPorNombre(?string $texto = null): void
    {
        if (! $this->usaCredito() || self::soloDigitos($this->clienteDni) !== '') {
            return;
        }

        $nombre = trim((string) $texto);
        $cliente = $nombre === '' ? null : Cliente::query()->activos()->conNombre($nombre)->first();

        $this->clienteId = $cliente instanceof Cliente ? $cliente->id : null;
    }

    /**
     * ¿Algo de esta venta va al crédito?
     */
    public function usaCredito(): bool
    {
        return $this->formaPago === 'credito'
            || ($this->formaPago === 'mixto' && in_array('credito', $this->mixtas, true));
    }

    /**
     * Lo que debe el cliente elegido, para mostrarlo antes de fiarle más.
     */
    public function saldoDelCliente(): ?string
    {
        if ($this->clienteId === null) {
            return null;
        }

        $saldo = Cliente::query()->whereKey($this->clienteId)->value('saldo_credito');

        return $saldo === null ? null : Dinero::redondear((string) $saldo);
    }

    /**
     * Al fiar, la venta va a nombre de alguien: si estaba en consumidor
     * final, pasa a identidad (lo más común en el mostrador).
     */
    private function pedirClienteSiSeFia(): void
    {
        if ($this->usaCredito() && $this->tipoCliente === 'final') {
            $this->tipoCliente = 'dni';
            $this->conRtn = true;
            $this->errorCliente = '';
        }
    }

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

        if ($this->tipoCliente === 'dni') {
            $digitos = self::soloDigitos($this->clienteDni);

            // 16-dic-2026: para fiar la identidad es opcional; si se escribe, completa.
            $opcional = $this->usaCredito() && ! $this->exigeIdentificacion();

            if (! ($opcional && $digitos === '') && strlen($digitos) !== 13) {
                $this->errorCliente = 'La identidad son 13 dígitos. Ejemplo: 0801-1990-12345';

                return false;
            }

            if (trim($this->clienteNombre) === '') {
                $this->errorCliente = $this->usaCredito()
                    ? 'Falta el nombre completo de quien se lleva el fiado.'
                    : 'Falta el nombre completo: va impreso en la factura.';

                return false;
            }

            return true;
        }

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

        /*
         * Con identidad no se registra cliente: el nombre y el DNI se copian
         * a la venta. Salvo que ya exista (lo encontró buscarPorDni) o que se
         * fíe: entonces la venta queda en su cuenta (CobrarVentaService lo
         * crea si es la primera vez).
         */
        if ($this->tipoCliente === 'dni') {
            return $this->clienteId !== null ? Cliente::query()->find($this->clienteId) : null;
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

    /**
     * ¿Esta venta sale con factura (CAI)? Misma regla que el servicio.
     */
    private function emitirFactura(): ?bool
    {
        return $this->tienda()->eligeFacturaPorVenta() ? $this->documento === 'factura' : null;
    }

    /**
     * Factura de más de L 10,000 (5-dic-2026): lleva RTN o identidad.
     */
    public function exigeIdentificacion(): bool
    {
        if ($this->lineas === [] || ! CobrarVentaService::emiteFactura($this->tienda(), $this->emitirFactura())) {
            return false;
        }

        return Dinero::comparar($this->totales()['total'], $this->umbralIdentificacion()) > 0;
    }

    public function umbralIdentificacion(): string
    {
        return (string) config('honduras.sar.factura_identificacion_desde', '10000.00');
    }

    private function textoIdentificacion(): string
    {
        return 'Factura de más de '.Dinero::formatear($this->umbralIdentificacion()).': lleva RTN o identidad de quien compra.';
    }

    private function pedirIdentificacionSiHaceFalta(): void
    {
        if ($this->tipoCliente === 'final' && $this->exigeIdentificacion()) {
            $this->elegirTipoCliente('rtn');
        }
    }

    private static function soloDigitos(string $texto): string
    {
        return preg_replace('/\D/', '', $texto) ?? '';
    }

    // ── Totales ───────────────────────────────────────────────────────────

    /**
     * @return array<string, string>
     */
    public function totales(): array
    {
        $calculada = app(CalculadoraDeVenta::class)->calcular($this->lineasDeDominio());

        /*
         * Lo exento se separa de la base: en una abarrotería la canasta básica
         * va al 0 % y, sumada a la base imponible, haría creer que se cobró
         * ISV sobre el frijol.
         */
        $exento = Dinero::n(0);

        foreach ($calculada->lineas as $linea) {
            if (Dinero::esCero($linea->origen->tasaIsv)) {
                $exento = Dinero::sumar($exento, $linea->total);
            }
        }

        return [
            'subtotal' => $calculada->subtotal,
            'exento'   => Dinero::redondear($exento),
            'base'     => Dinero::redondear(Dinero::restar($calculada->baseImponible, $exento)),
            'isv'      => $calculada->isv,
            'total'    => $calculada->total,
        ];
    }

    /**
     * Todo lo que la clienta puso sobre el mostrador, en cualquier forma.
     */
    private function recibido(): string
    {
        return Dinero::sumar($this->efectivo, $this->tarjeta, $this->sinContacto, $this->transferencia, $this->credito);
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
        // Con el selector de presentación abierto, F2 no cobra: falta decidir
        // qué se lleva la clienta.
        if ($this->lineas === [] || $this->sesion() === null || $this->cerrando || $this->presentaciones !== null || $this->poniendoEnEspera) {
            return;
        }

        $this->formaPago = 'efectivo';
        $this->prellenarPago();

        /*
         * Con factura a pedido arranca en RECIBO: la mayoría de lo que se
         * vende en el mostrador es a público general, y la factura se pide.
         * Sin factura a pedido no hay nada que elegir.
         */
        $this->documento = $this->tienda()->eligeFacturaPorVenta() ? 'recibo' : 'factura';
        $this->pedirIdentificacionSiHaceFalta();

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
        $this->mixtas = [];
        $this->prellenarPago();
        $this->pedirClienteSiSeFia();
    }

    /**
     * Mixto: agrega o quita una forma de la combinación. Al quitarla, su
     * monto se borra; si no, se cobraría algo que ya no está en pantalla.
     */
    public function alternarMixta(string $forma): void
    {
        if ($this->formaPago !== 'mixto' || ! array_key_exists($forma, self::COMBINABLES)) {
            return;
        }

        if (in_array($forma, $this->mixtas, true)) {
            $this->mixtas = array_values(array_diff($this->mixtas, [$forma]));
            $this->fijarMonto($forma, '');

            return;
        }

        // En el orden de la lista, no en el de los toques.
        $this->mixtas = array_values(array_intersect(array_keys(self::COMBINABLES), [...$this->mixtas, $forma]));
        $this->pedirClienteSiSeFia();
    }

    /**
     * «Lo que falta»: completa el total con esta forma.
     */
    public function completarCon(string $forma): void
    {
        if (! array_key_exists($forma, self::COMBINABLES)) {
            return;
        }

        $actual = $this->montoDe($forma);
        $this->fijarMonto($forma, Dinero::redondear(Dinero::sumar($actual === '' ? '0' : $actual, $this->falta())));
    }

    public function montoDe(string $forma): string
    {
        return match ($forma) {
            'efectivo'      => $this->efectivo,
            'tarjeta'       => $this->tarjeta,
            'sin_contacto'  => $this->sinContacto,
            'transferencia' => $this->transferencia,
            'credito'       => $this->credito,
            default         => '',
        };
    }

    private function fijarMonto(string $forma, string $monto): void
    {
        match ($forma) {
            'efectivo'      => $this->efectivo = $monto,
            'tarjeta'       => $this->tarjeta = $monto,
            'sin_contacto'  => $this->sinContacto = $monto,
            'transferencia' => $this->transferencia = $monto,
            'credito'       => $this->credito = $monto,
            default         => null,
        };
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
        $this->sinContacto = '';
        $this->transferencia = '';
        $this->credito = '';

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

        if ($this->formaPago === 'sin_contacto') {
            $this->sinContacto = Dinero::redondear($total);

            return;
        }

        if ($this->formaPago === 'transferencia') {
            $this->transferencia = Dinero::redondear($total);
        }

        // Fiado: todo el total va a la cuenta del cliente.
        if ($this->formaPago === 'credito') {
            $this->credito = Dinero::redondear($total);
        }

        // Mixto queda en cero: cómo se reparte lo decide la clienta, y
        // adivinarlo acá sería estorbar.
    }

    /**
     * Factura con CAI o recibo, en una tienda con factura a pedido.
     *
     * Un recibo no va a nombre de nadie: elegirlo vuelve a consumidor final.
     */
    public function elegirDocumento(string $documento): void
    {
        if (! in_array($documento, ['factura', 'recibo'], true) || ! $this->tienda()->eligeFacturaPorVenta()) {
            return;
        }

        $this->documento = $documento;

        // Un recibo fiado sigue a nombre de quien se lo lleva (5-dic-2026).
        if ($documento === 'recibo' && ! $this->usaCredito()) {
            $this->elegirTipoCliente('final');
        }

        $this->pedirIdentificacionSiHaceFalta();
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
        if ($this->tipoCliente === 'final' && $this->exigeIdentificacion()) {
            $this->errorCliente = $this->textoIdentificacion();

            return;
        }

        if ($this->tipoCliente === 'final' && $this->usaCredito()) {
            $this->errorCliente = self::TEXTO_CREDITO;

            return;
        }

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

        foreach ([[FormaPago::Tarjeta, $this->tarjeta], [FormaPago::SinContacto, $this->sinContacto], [FormaPago::Transferencia, $this->transferencia], [FormaPago::Credito, $this->credito]] as [$forma, $monto]) {
            if (! Dinero::esCero($monto)) {
                $pagos[] = new PagoDeVenta($forma, Dinero::redondear($monto));
            }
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
                emitirFactura: $this->emitirFactura(),
                nombreCliente: $this->tipoCliente === 'final' || $cliente instanceof Cliente ? null : trim($this->clienteNombre),
                // Sin identidad (fiado con solo el nombre) va null, no "".
                dniCliente: $this->tipoCliente === 'dni' && self::soloDigitos($this->clienteDni) !== '' ? self::soloDigitos($this->clienteDni) : null,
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
        $this->sinContacto = '';
        $this->transferencia = '';
        $this->credito = '';
        $this->mixtas = [];
        $this->conRtn = false;
        $this->tipoCliente = 'final';
        $this->documento = 'factura';
        $this->cantidadPendiente = null;
        $this->quitarCliente();
        $this->cerrarModificadores();
        // Si era una cuenta en espera, se cobró: ya no es de nadie.
        $this->cuentaNombre = null;
        $this->cuentaDesde = null;
        // El carrito guardado muere con la venta: ya se cobró.
        $this->persistirCarrito();
        // Clave nueva: la siguiente venta es otra operación.
        $this->claveIdempotencia = (string) Str::uuid();
        $this->limpiarBusqueda();

        /*
         * 5-dic-2026: "al darle cobrar, que se abra directo la impresión".
         * Configurable por tienda; en la PC de la caja Chrome imprime sin
         * diálogo (--kiosk-printing, instalacion/windows/3-caja.ps1).
         */
        if ($this->tienda()->imprimir_al_cobrar) {
            $this->dispatch('imprimir-documento', url: route('venta.ticket', $venta));
        }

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
                 * Si la tienda apagó «Imprimir el ticket al cobrar», este
                 * botón es la única forma de sacarlo; si no, es reimprimir.
                 */
                Action::make('imprimir')
                    ->label($this->tienda()->imprimir_al_cobrar ? 'Reimprimir ticket' : 'Imprimir ticket')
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
        return LineasDeCarrito::aDominio($this->lineas);
    }

    /**
     * "Si no hay champú para completar el acondicionador, no se puede vender
     * ese combo" (14-dic-2026). Lo que ya está en la venta cuenta. Con la
     * tienda que permite existencia negativa, no se frena.
     */
    private function faltaParaElCombo(Variante $combo, string $cantidad): ?string
    {
        if ($this->tienda()->permitir_existencia_negativa) {
            return null;
        }

        $partes = $combo->componentes()->with(['componente.producto:id,nombre', 'componente.base'])->get();

        if ($partes->isEmpty()) {
            return null;
        }

        $enLaVenta = '0';

        foreach ($this->lineas as $linea) {
            if ((int) ($linea['variante_id'] ?? 0) === $combo->id && is_numeric($linea['cantidad'] ?? null)) {
                $enLaVenta = Dinero::sumar($enLaVenta, (string) $linea['cantidad']);
            }
        }

        $combos = Dinero::sumar($enLaVenta, $cantidad);

        foreach ($partes as $parte) {
            $producto = $parte->componente;

            if (! $producto instanceof Variante || ! $producto->varianteDeExistencia()->controla_existencia) {
                continue;
            }

            $necesita = Dinero::multiplicar(Dinero::multiplicar((string) $parte->cantidad, $combos), $producto->variante_base_id !== null ? (string) $producto->factor_base : '1');
            $hay = (string) (Existencia::query()
                ->where('tienda_id', $this->tienda()->id)
                ->where('variante_id', $producto->varianteDeExistencia()->id)
                ->value('cantidad') ?? '0');

            if (Dinero::comparar($hay, $necesita, Cantidad::ESCALA) < 0) {
                return "No alcanza para «{$combo->producto->nombre}»: de {$producto->producto->nombre} hay ".Cantidad::formatear($hay).'. Vendé los que sí hay por separado.';
            }
        }

        return null;
    }

    private function porCodigoExacto(string $texto): ?Variante
    {
        $codigo = CodigoBarra::normalizar($texto);

        /*
         * Solo lo que se puede vender: una presentación desactivada o un
         * producto dado de baja NO se agregan aunque su código siga impreso
         * en el estante. Antes el código de barras se saltaba este filtro y
         * vendía lo que la dueña ya había retirado.
         */
        $porBarra = CodigoBarra::query()
            ->where('codigo', $codigo)
            ->whereHas('variante', fn ($v) => $v->where('activo', true)
                ->whereHas('producto', fn ($p) => $p->where('activo', true)))
            ->first();

        if ($porBarra instanceof CodigoBarra) {
            return $porBarra->variante;
        }

        return Variante::query()
            ->activas()
            ->whereHas('producto', fn ($p) => $p->where('activo', true))
            ->where('sku', $texto)
            ->first();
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

        // Sin líneas no hay cuenta: se vació o se cobró.
        if ($this->lineas === []) {
            $this->cuentaNombre = null;
            $this->cuentaDesde = null;
        }

        app(CarritoService::class)->guardar($sesion, $this->usuario(), $this->lineas);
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

    /**
     * Con qué billete puede pagar la clienta: el monto exacto y los
     * redondeos a 20, 50, 100, 200, 500 y 1,000 que quedan por encima
     * (14-oct-2026). Para L 54.00: exacto, 60, 100, 200, 500.
     *
     * @return list<string>
     */
    public function billetesSugeridos(): array
    {
        $total = Dinero::n($this->totales()['total']);

        if (Dinero::comparar($total, '0') <= 0) {
            return [];
        }

        $sugeridos = [Dinero::redondear($total)];

        foreach (['20', '50', '100', '200', '500', '1000'] as $billete) {
            $veces = bcdiv($total, $billete, 0);
            $monto = Dinero::redondear(bcmul($veces, $billete, 2));

            if (Dinero::comparar($monto, $total) < 0) {
                $monto = Dinero::redondear(bcmul(bcadd($veces, '1', 0), $billete, 2));
            }

            if (Dinero::comparar($monto, $total) > 0 && ! in_array($monto, $sugeridos, true)) {
                $sugeridos[] = $monto;
            }
        }

        return array_slice($sugeridos, 0, 5);
    }

    private function resaltar(int $indice): void
    {
        $this->resaltada = $indice;
        $this->toques++;
    }

    /**
     * Las líneas que piden más de lo que el sistema dice que hay
     * (14-oct-2026). La tienda eligió "deja vender y avisa": este es el aviso,
     * ANTES de cobrar y no después. El fardo cuenta por sus unidades, y dos
     * líneas del mismo producto se suman antes de comparar.
     *
     * Dos queries para todo el carrito, no una por línea (§12).
     *
     * @return array<int, array{texto: string, bloquea: bool, rechazo: string}>
     */
    public function avisosDeExistencia(): array
    {
        if ($this->lineas === [] || ! Negocio::actual()->usa('inventario')) {
            return [];
        }

        $variantes = Variante::query()
            ->with([
                'base:id,controla_existencia',
                'producto:id,nombre,unidad_id',
                'producto.unidad:id,nombre,abreviatura',
                // La caja surtida descuenta de lo que trae (6-dic-2026).
                'componentes.componente:id,producto_id,variante_base_id,factor_base,controla_existencia',
                'componentes.componente.base:id,controla_existencia',
                'componentes.componente.producto:id,nombre,unidad_id',
                'componentes.componente.producto.unidad:id,nombre,abreviatura',
            ])
            ->whereIn('id', array_unique(array_map(static fn (array $l): int => (int) $l['variante_id'], $this->lineas)))
            ->get(['id', 'producto_id', 'variante_base_id', 'factor_base', 'controla_existencia'])
            ->keyBy('id');

        $pedido = [];
        /** @var array<int, list<array{0: int, 1: Variante}>> $basesDeLinea lo que descuenta cada línea */
        $basesDeLinea = [];

        foreach ($this->lineas as $i => $linea) {
            $variante = $variantes->get((int) $linea['variante_id']);

            if (! $variante instanceof Variante) {
                continue;
            }

            // Cada producto que trae la caja, por las cajas; o la línea misma.
            $partes = $variante->componentes->isNotEmpty()
                ? $variante->componentes
                    ->filter(static fn (VarianteComponente $c): bool => $c->componente instanceof Variante)
                    ->map(static fn (VarianteComponente $c): array => [$c->componente, Dinero::multiplicar($linea['cantidad'], $c->cantidad)])
                    ->values()
                    ->all()
                : [[$variante, $linea['cantidad']]];

            foreach ($partes as [$parte, $cantidad]) {
                /** @var Variante $parte */
                if (! $parte->varianteDeExistencia()->controla_existencia) {
                    continue;
                }

                $baseId = $parte->varianteDeExistencia()->id;
                $factor = $parte->variante_base_id !== null ? $parte->factor_base : '1';
                $pedido[$baseId] = Dinero::sumar($pedido[$baseId] ?? '0', Dinero::multiplicar($cantidad, $factor));
                $basesDeLinea[$i][] = [$baseId, $parte];
            }
        }

        if ($pedido === []) {
            return [];
        }

        $hay = Existencia::query()
            ->where('tienda_id', $this->tienda()->id)
            ->whereIn('variante_id', array_keys($pedido))
            ->pluck('cantidad', 'variante_id');

        $bloquea = ! $this->tienda()->permitir_existencia_negativa;
        $avisos = [];

        foreach ($basesDeLinea as $i => $bases) {
            $esSurtida = $variantes->get((int) $this->lineas[$i]['variante_id'])?->componentes->isNotEmpty() === true;

            foreach ($bases as [$baseId, $variante]) {
                $disponible = (string) ($hay[$baseId] ?? '0');

                if (Dinero::comparar($pedido[$baseId], $disponible, 3) <= 0) {
                    continue;
                }

                $unidad = $variante->producto->unidad;
                $cuanto = $unidad instanceof Unidad ? $unidad->enTexto($disponible) : Cantidad::formatear($disponible);
                $nombre = $variante->producto->nombre;

                $sinNada = Dinero::comparar($disponible, '0', 3) <= 0;

                $avisos[$i] = $esSurtida
                    ? [
                        'texto' => $sinNada
                            ? ($bloquea ? "No hay «{$nombre}» para la caja" : "El sistema dice que no hay «{$nombre}»: se vende igual")
                            : ($bloquea ? "De «{$nombre}» solo hay {$cuanto}" : "De «{$nombre}» el sistema dice que hay {$cuanto}: se vende igual"),
                        'bloquea' => $bloquea,
                        'rechazo' => "La caja trae «{$nombre}» y ".($sinNada ? 'no hay en existencia' : "solo hay {$cuanto}").'. Para venderla, registrá la entrada o ajustá el inventario.',
                    ]
                    : [
                        'texto' => $sinNada
                            ? ($bloquea ? 'No hay en existencia' : 'El sistema dice que no hay: se vende igual')
                            : ($bloquea ? "Solo hay {$cuanto} disponibles" : "El sistema dice que hay {$cuanto}: se vende igual"),
                        'bloquea' => $bloquea,
                        'rechazo' => $sinNada
                            ? 'No hay «'.$nombre.'» en existencia. Para venderlo, registrá la entrada o ajustá el inventario.'
                            : "Solo hay {$cuanto} de «".$nombre.'». Para vender más, primero ajustá el inventario.',
                    ];

                break;
            }
        }

        return $avisos;
    }

    /**
     * Con la tienda que NO vende sin existencia (5-dic-2026): lo que no
     * alcanza no entra al carrito. La línea vuelve a como estaba y se avisa
     * cuánto hay; para vender más, primero se ajusta el inventario.
     *
     * @param array<int, array<string, mixed>> $antes
     */
    private function excedeExistencia(int $indice, array $antes): bool
    {
        $aviso = $this->avisosDeExistencia()[$indice] ?? null;

        if ($aviso === null || ! $aviso['bloquea']) {
            return false;
        }

        $this->lineas = $antes;
        $this->avisar($aviso['rechazo']);

        return true;
    }

    private function avisar(string $mensaje): void
    {
        Notification::make()->title($mensaje)->danger()->send();
    }

    private ?Tienda $tiendaMemo = null;

    /**
     * El nombre del cliente se ve en mayúsculas mientras se escribe, si la
     * tienda lo pide (6-dic-2026). Se guarda así en el modelo y en la venta.
     */
    public function enMayusculas(): bool
    {
        return Mayusculas::activas();
    }

    /**
     * Se consulta varias veces por render (modo de venta, CAI, factura a
     * pedido): se memoriza dentro del request, igual que la sesión.
     */
    private function tienda(): Tienda
    {
        return $this->tiendaMemo ??= Tienda::query()->activas()->firstOrFail();
    }

    private function usuario(): User
    {
        /** @var User $user */
        $user = Auth::user();

        return $user;
    }
}
