<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\CodigoBarra;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Venta\CalculadoraDeVenta;
use App\Services\Venta\CobrarVentaService;
use App\Support\Dinero;
use BackedEnum;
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
    protected string $view = 'filament.pages.punto-de-venta';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    public string $busqueda = '';

    /** @var array<int, array<string, mixed>> */
    public array $lineas = [];

    /** @var array<int, array<string, mixed>> */
    public array $sugerencias = [];

    public bool $cobrando = false;

    public string $efectivo = '';

    public string $tarjeta = '';

    public ?int $sesionId = null;

    public string $montoApertura = '500.00';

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

    public function mount(): void
    {
        $this->claveIdempotencia = (string) Str::uuid();
        $this->sesionId = app(AbrirCajaService::class)->abiertaDe($this->tienda())?->id;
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

            Notification::make()->title('Caja abierta')->success()->send();
        } catch (GrupoOlympoException $e) {
            $this->avisar($e->getMessage());
        }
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
     * Si el texto coincide EXACTO con un código de barras o un SKU, se agrega
     * de una: ese es el disparo del lector, y no debe pedir confirmación. Si
     * no, se ofrecen coincidencias por nombre.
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
            return;
        }

        $variante = $this->porCodigoExacto($texto);

        if ($variante instanceof Variante) {
            $this->agregar($variante->id);

            return;
        }

        $this->sugerencias = Variante::query()
            ->activas()
            ->whereHas('producto', fn ($q) => $q->where('activo', true)
                ->where('nombre', 'ilike', "%{$texto}%"))
            ->with('producto:id,nombre')
            ->limit(8)
            ->get()
            ->map(fn (Variante $v): array => [
                'id'       => $v->id,
                'etiqueta' => trim($v->producto->nombre.' '.($v->nombre_variante ?? '')),
                'precio'   => Dinero::formatear($v->precio_venta),
            ])
            ->all();

        // Una sola coincidencia: el Enter la agrega. La cajera no debería
        // tener que elegir entre una opción.
        if (count($this->sugerencias) === 1) {
            $this->agregar((int) $this->sugerencias[0]['id']);
        }
    }

    public function agregar(int $varianteId): void
    {
        $variante = Variante::with('producto:id,nombre')->find($varianteId);

        if (! $variante instanceof Variante) {
            return;
        }

        $this->limpiarBusqueda();

        // Si ya está en el carrito, sube la cantidad en vez de duplicar la
        // línea: dos cafés iguales son "2×", no dos renglones.
        foreach ($this->lineas as $i => $linea) {
            if ($linea['variante_id'] === $varianteId) {
                $this->lineas[$i]['cantidad'] = Dinero::redondear(
                    Dinero::sumar($linea['cantidad'], '1'),
                    3
                );

                return;
            }
        }

        $this->lineas[] = [
            'variante_id' => $variante->id,
            'descripcion' => trim($variante->producto->nombre.' '.($variante->nombre_variante ?? '')),
            'cantidad'    => '1.000',
            'precio'      => (string) $variante->precio_venta,
            'tasa'        => (string) $variante->tasa_isv,
            'costo'       => (string) $variante->costo,
        ];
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
    }

    public function quitar(int $indice): void
    {
        unset($this->lineas[$indice]);
        $this->lineas = array_values($this->lineas);
    }

    public function vaciar(): void
    {
        $this->lineas = [];
        $this->cobrando = false;
        $this->limpiarBusqueda();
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

    public function vuelto(): string
    {
        $recibido = Dinero::sumar($this->efectivo, $this->tarjeta);
        $vuelto = Dinero::restar($recibido, $this->totales()['total']);

        return Dinero::esNegativo($vuelto) ? Dinero::redondear(0) : Dinero::redondear($vuelto);
    }

    public function falta(): string
    {
        $recibido = Dinero::sumar($this->efectivo, $this->tarjeta);
        $falta = Dinero::restar($this->totales()['total'], $recibido);

        return Dinero::esNegativo($falta) ? Dinero::redondear(0) : Dinero::redondear($falta);
    }

    // ── Cobro ─────────────────────────────────────────────────────────────

    /**
     * F2. Sugiere el efectivo redondeado hacia arriba a la decena (§14:
     * "defaults inteligentes"): si el total es 87.00, la clienta casi siempre
     * paga con 90 o 100.
     */
    public function abrirCobro(): void
    {
        if ($this->lineas === [] || $this->sesion() === null) {
            return;
        }

        $total = $this->totales()['total'];
        $decenas = (int) ceil((float) $total / 10) * 10;

        $this->efectivo = Dinero::redondear((string) $decenas);
        $this->tarjeta = '';
        $this->cobrando = true;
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

        $pagos = [];

        if (! Dinero::esCero($this->tarjeta)) {
            $pagos[] = new PagoDeVenta(FormaPago::Tarjeta, Dinero::redondear($this->tarjeta));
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
        $this->efectivo = '';
        $this->tarjeta = '';
        // Clave nueva: la siguiente venta es otra operación.
        $this->claveIdempotencia = (string) Str::uuid();
        $this->limpiarBusqueda();

        Notification::make()
            ->title("Venta {$venta->numero} cobrada")
            ->body(Dinero::esCero($vuelto) ? 'Sin vuelto.' : 'Vuelto: '.Dinero::formatear($vuelto))
            ->success()
            ->send();
    }

    /**
     * @return array<int, LineaDeVenta>
     */
    private function lineasDeDominio(): array
    {
        return array_map(
            static fn (array $l): LineaDeVenta => new LineaDeVenta(
                varianteId: (int) $l['variante_id'],
                descripcion: (string) $l['descripcion'],
                cantidad: (string) $l['cantidad'],
                precioUnitario: (string) $l['precio'],
                tasaIsv: (string) $l['tasa'],
                costoUnitario: (string) $l['costo'],
            ),
            array_values($this->lineas),
        );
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

    private function limpiarBusqueda(): void
    {
        $this->busqueda = '';
        $this->sugerencias = [];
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
