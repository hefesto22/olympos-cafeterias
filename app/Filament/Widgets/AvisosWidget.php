<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Enums\ModoVenta;
use App\Filament\Resources\Cais\CaiResource;
use App\Filament\Resources\CajaSesiones\CajaSesionResource;
use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Filament\Resources\Lotes\LoteResource;
use App\Models\Cai;
use App\Models\CajaSesion;
use App\Models\Existencia;
use App\Models\Lote;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\Variante;
use App\Support\DiaDeCaja;
use App\Support\Negocio;
use App\Support\Permisos;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Lo que hay que atender hoy, arriba de todo (§14).
 *
 * ── Qué cuenta como aviso ────────────────────────────────────────────────
 * Solo cosas que se acaban o que frenan la operación: el turno sin abrir, el
 * CAI por agotarse, las fotos o los códigos que faltan. Nada de métricas: esas están abajo
 * y no piden nada.
 *
 * Un aviso que no se puede accionar es ruido, y el ruido enseña a ignorar el
 * tablero entero.
 */
class AvisosWidget extends StatsOverviewWidget
{
    use HasWidgetShield;

    protected static ?int $sort = -1;

    protected function getColumns(): int
    {
        return Negocio::actual()->usa('inventario') ? 4 : 3;
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $avisos = [
            $this->turno(),
            ...$this->porRevisar(),
            // La facturación es de la dueña (5-dic-2026): el administrador y
            // la cajera no ven el CAI, ni siquiera como aviso.
            ...(CaiResource::canViewAny() ? [$this->cai()] : []),
            $this->hayCajaDeTarjetas() ? $this->fotos() : $this->codigos(),
        ];

        if (Negocio::actual()->usa('inventario')) {
            $avisos[] = $this->inventario();

            $perdida = $this->conPerdida();

            if ($perdida instanceof Stat) {
                $avisos[] = $perdida;
            }

            $vencimientos = $this->vencimientos();

            if ($vencimientos instanceof Stat) {
                $avisos[] = $vencimientos;
            }
        }

        return $avisos;
    }

    /**
     * Lotes vencidos o que vencen en 30 días (4-dic-2026). Solo aparece si
     * hay algo: una tienda sin perecederos no tiene por qué ver la tarjeta.
     */
    private function vencimientos(): ?Stat
    {
        $vencidos = Lote::query()->vencidos()->count();
        $porVencer = Lote::query()->porVencer()->count();

        if ($vencidos + $porVencer === 0) {
            return null;
        }

        $descripcion = implode(' · ', array_filter([
            $vencidos > 0 ? self::cuantos($vencidos, 'lote vencido', 'lotes vencidos') : null,
            $porVencer > 0 ? self::cuantos($porVencer, 'vence en 30 días', 'vencen en 30 días') : null,
        ]));

        return Stat::make('Vencimientos', (string) ($vencidos + $porVencer))
            ->description($descripcion)
            ->descriptionIcon('heroicon-m-calendar-days')
            ->color($vencidos > 0 ? 'danger' : 'warning')
            ->url(LoteResource::canViewAny() ? LoteResource::getUrl('index') : null);
    }

    /**
     * El inventario en una tarjeta: lo vendido sin existencia (13-oct-2026),
     * lo agotado y lo que bajó del mínimo (3-dic-2026, supermercado).
     *
     * Manda lo más grave: vender sin existencia descuadra el kardex; un
     * agotado ya es venta perdida; por agotarse es la hora de pedir. Lo demás
     * va en la descripción, para que nada se esconda detrás de otra cosa. El
     * clic lleva a Existencias con el filtro puesto.
     */
    private function inventario(): Stat
    {
        $porRevisar = Existencia::query()->porRevisar()->count();
        $agotados = Existencia::query()->agotadas()->count();
        $porAgotarse = Existencia::query()->porAgotarse()->count();

        if ($porRevisar + $agotados + $porAgotarse === 0) {
            return Stat::make('Inventario', 'Cuadra')
                ->description('Nada agotado ni debajo del mínimo')
                ->descriptionIcon('heroicon-m-archive-box')
                ->color('success');
        }

        $partes = [
            'revisar'      => $porRevisar > 0 ? self::cuantos($porRevisar, 'por revisar', 'por revisar') : null,
            'agotados'     => $agotados > 0 ? self::cuantos($agotados, 'agotado', 'agotados') : null,
            'por_agotarse' => $porAgotarse > 0 ? self::cuantos($porAgotarse, 'por agotarse', 'por agotarse') : null,
        ];
        $partes = array_filter($partes);
        $principal = (string) array_key_first($partes);
        $titulo = (string) array_shift($partes);

        $descripcion = $partes !== []
            ? implode(' · ', $partes)
            : match ($principal) {
                'revisar'  => 'Se vendió sin existencia: contá y ajustá',
                'agotados' => 'Se terminaron: hay que pedir',
                default    => 'Bajaron del mínimo: es hora de pedir',
            };

        return Stat::make('Inventario', $titulo)
            ->description($descripcion)
            ->descriptionIcon($principal === 'por_agotarse' ? 'heroicon-m-bell-alert' : 'heroicon-m-exclamation-triangle')
            ->color($principal === 'por_agotarse' ? 'warning' : 'danger')
            // La cajera ve el aviso pero no Existencias: sin enlace, no un 403.
            ->url(ExistenciaResource::canViewAny() ? ExistenciaResource::getUrl('index', [
                'filters' => [$principal === 'revisar' ? 'por_revisar' : $principal => ['isActive' => true]],
            ]) : null);
    }

    /**
     * Lo que se vende por debajo del costo (14-dic-2026): la compra llegó más
     * cara y el precio a mano se quedó en el de antes. Solo aparece si hay
     * alguno, y solo a quien ve costos (Existencias): el costo no es de la
     * cajera (§9.E7).
     */
    private function conPerdida(): ?Stat
    {
        if (! ExistenciaResource::canViewAny()) {
            return null;
        }

        $cuantos = Existencia::query()->conPerdida()->count();

        if ($cuantos === 0) {
            return null;
        }

        return Stat::make('Con pérdida', (string) $cuantos)
            ->description($cuantos === 1 ? 'Un producto se vende por debajo del costo' : "{$cuantos} productos se venden por debajo del costo")
            ->descriptionIcon('heroicon-m-arrow-trending-down')
            ->color('danger')
            ->url(ExistenciaResource::getUrl('index', ['filters' => ['con_perdida' => ['isActive' => true]]]));
    }

    private static function cuantos(int $n, string $uno, string $varios): string
    {
        return $n === 1 ? "1 {$uno}" : "{$n} {$varios}";
    }

    private function turno(): Stat
    {
        // 5-dic-2026: cada caja tiene su turno. Primero el de quien mira.
        $abierta = CajaSesion::query()->with(['usuario:id,name', 'caja:id,nombre'])->abiertas()
            ->where('usuario_id', auth()->id())
            ->first();

        if (! $abierta instanceof CajaSesion) {
            $otras = CajaSesion::query()->with(['usuario:id,name', 'caja:id,nombre'])->abiertas()->get();

            if ($otras->isNotEmpty()) {
                return Stat::make('Cajas', $otras->count() === 1 ? '1 abierta' : $otras->count().' abiertas')
                    ->description($otras->map(fn (CajaSesion $s): string => $s->caja->nombre.': '.$s->usuario->name)->implode(' · '))
                    ->descriptionIcon('heroicon-m-lock-open')
                    ->color('success');
            }

            // Sin turno no se cobra (§8.4). Es lo primero de la mañana.
            return Stat::make('Caja', 'Cerrada')
                ->description('Abrí el turno para empezar a cobrar')
                ->descriptionIcon('heroicon-m-lock-closed')
                ->color('warning');
        }

        /*
         * §8.4: el panel alerta el turno que quedó abierto de un día
         * anterior. Las ventas ya salen con la fecha de hoy, pero el arqueo
         * va a juntar varios días hasta que alguien lo cierre.
         */
        if (DiaDeCaja::turnoViejo($abierta)) {
            return Stat::make('Caja', 'Abierta desde el '.$abierta->abierta_en->format('d/m'))
                ->description('Cerrá el turno: el arqueo está juntando más de un día')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color('warning');
        }

        return Stat::make($abierta->caja->nombre, 'Abierta')
            ->description($abierta->usuario->name.' · desde las '.$abierta->abierta_en->format('H:i'))
            ->descriptionIcon('heroicon-m-lock-open')
            ->color('success');
    }

    /**
     * Los turnos que se cerraron solos a las 11:59 p. m. y falta contar
     * (4-dic-2026). Solo aparece si hay alguno.
     *
     * @return array<int, Stat>
     */
    private function porRevisar(): array
    {
        // Mismo alcance que Cortes de caja (§9.E6): la cajera cuenta los suyos.
        $usuario = auth()->user();
        $cuantos = CajaSesion::query()
            ->porRevisar()
            ->when($usuario !== null && ! $usuario->can(Permisos::revisarCaja()), fn ($q) => $q->where('usuario_id', $usuario?->id))
            ->count();

        if ($cuantos === 0) {
            return [];
        }

        return [
            Stat::make('Cierres por revisar', (string) $cuantos)
                ->description($cuantos === 1
                    ? 'Un turno se cerró solo a las 11:59 p. m.: falta contarlo'
                    : "{$cuantos} turnos se cerraron solos: falta contarlos")
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color('danger')
                ->url(CajaSesionResource::getUrl('index', ['filters' => ['estado' => ['value' => 'por_revisar']]])),
        ];
    }

    private function cai(): Stat
    {
        $cai = Cai::query()->where('uso', 'factura')->activos()->first();

        if (! $cai instanceof Cai) {
            /*
             * Sin CAI la cafetería opera igual, emitiendo tickets internos.
             * No es una alarma: es el estado normal hasta que el SAR emita
             * uno. Por eso va en gris y no en rojo.
             */
            return Stat::make('Facturación', 'Ticket interno')
                ->description('Sin CAI: los documentos no dan crédito fiscal')
                ->descriptionIcon('heroicon-m-document-text')
                ->color('gray');
        }

        if ($cai->estaVencido()) {
            return Stat::make('CAI', 'Vencido')
                ->description('Venció el '.$cai->fecha_limite_emision->format('d/m/Y').' · tramitá uno nuevo')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color('danger');
        }

        if ($cai->estaAgotado()) {
            return Stat::make('CAI', 'Agotado')
                ->description('Se acabó el rango autorizado · tramitá uno nuevo')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color('danger');
        }

        $dias = $cai->diasParaVencer();

        return Stat::make('CAI', $cai->disponibles().' facturas')
            ->description("Vence en {$dias} días")
            ->descriptionIcon('heroicon-m-document-check')
            // Tramitar uno nuevo en el SAR lleva días: avisar con el rango en
            // cero es avisar tarde.
            ->color($cai->porAgotarse() || $dias <= 30 ? 'warning' : 'success');
    }

    private function hayCajaDeTarjetas(): bool
    {
        return Tienda::query()
            ->activas()
            ->where('modo_venta', ModoVenta::Menu->value)
            ->exists();
    }

    /**
     * Caja de escáner (13-oct-2026): lo que frena la fila no es la foto, es
     * el producto SIN código. Se cobra buscándolo por nombre, con la clienta
     * esperando. Lo que se vende por libra no cuenta: ese se busca por nombre
     * a propósito.
     */
    private function codigos(): Stat
    {
        $sinCodigo = Variante::query()
            ->where('activo', true)
            ->whereDoesntHave('codigosBarra')
            ->whereHas('producto', fn ($q) => $q->where('activo', true)
                ->whereHas('unidad', fn ($u) => $u->where('permite_fraccion', false)))
            ->count();

        if ($sinCodigo === 0) {
            return Stat::make('Códigos de barras', 'Completo')
                ->description('Todo lo empacado se cobra escaneando')
                ->descriptionIcon('heroicon-m-qr-code')
                ->color('success');
        }

        return Stat::make('Códigos de barras', $sinCodigo === 1 ? '1 sin código' : "{$sinCodigo} sin código")
            ->description('Se cobran buscando por nombre: escaneá el empaque en Productos')
            ->descriptionIcon('heroicon-m-qr-code')
            ->color('warning');
    }

    private function fotos(): Stat
    {
        $catalogo = Negocio::actual()->texto('catalogo');

        /*
         * Con caja de tarjetas, la foto sale en CADA producto de la pantalla
         * de venta: todos cuentan. (Con caja de escáner este aviso no sale:
         * ahí lo que frena la fila es el código, ver codigos().)
         */
        $hayCajaDeTarjetas = $this->hayCajaDeTarjetas();

        $sinFoto = Producto::query()
            ->activos()
            ->when(! $hayCajaDeTarjetas, fn ($q) => $q->where('publicar_en_catalogo', true))
            ->whereDoesntHave('imagenPrincipal')
            ->count();

        if ($sinFoto === 0) {
            return Stat::make("Fotos del {$catalogo}", 'Completo')
                ->description('Todos los productos activos tienen foto')
                ->descriptionIcon('heroicon-m-camera')
                ->color('success');
        }

        /*
         * Es el aviso más accionable del tablero: sin foto, la tarjeta de la
         * pantalla de venta y la del menú público muestran una inicial gris.
         * Se arregla subiendo una imagen, y nadie lo nota hasta que alguien
         * lo dice.
         */
        return Stat::make("Fotos del {$catalogo}", $sinFoto === 1 ? '1 producto' : "{$sinFoto} productos")
            ->description($hayCajaDeTarjetas
                ? "Sin foto: se ven con una inicial en la venta y en el {$catalogo}"
                : "Sin foto: publicados en el {$catalogo} digital con una inicial")
            ->descriptionIcon('heroicon-m-camera')
            ->color('warning');
    }
}
