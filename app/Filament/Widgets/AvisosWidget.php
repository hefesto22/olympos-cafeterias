<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Models\Cai;
use App\Models\CajaSesion;
use App\Models\Producto;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Lo que hay que atender hoy, arriba de todo (§14).
 *
 * ── Qué cuenta como aviso ────────────────────────────────────────────────
 * Solo cosas que se acaban o que frenan la operación: el turno sin abrir, el
 * CAI por agotarse, las fotos que faltan. Nada de métricas: esas están abajo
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
        return 3;
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        return [
            $this->turno(),
            $this->cai(),
            $this->fotos(),
        ];
    }

    private function turno(): Stat
    {
        $abierta = CajaSesion::query()->with('usuario:id,name')->abiertas()->first();

        if (! $abierta instanceof CajaSesion) {
            // Sin turno no se cobra (§8.4). Es lo primero de la mañana.
            return Stat::make('Caja', 'Cerrada')
                ->description('Abrí el turno para empezar a cobrar')
                ->descriptionIcon('heroicon-m-lock-closed')
                ->color('warning');
        }

        return Stat::make('Caja', 'Abierta')
            ->description($abierta->usuario->name.' · desde las '.$abierta->abierta_en->format('H:i'))
            ->descriptionIcon('heroicon-m-lock-open')
            ->color('success');
    }

    private function cai(): Stat
    {
        $cai = Cai::query()->activos()->first();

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

    private function fotos(): Stat
    {
        $sinFoto = Producto::query()
            ->activos()
            ->whereDoesntHave('imagenPrincipal')
            ->count();

        if ($sinFoto === 0) {
            return Stat::make('Fotos del menú', 'Completo')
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
        return Stat::make('Fotos del menú', $sinFoto === 1 ? '1 producto' : "{$sinFoto} productos")
            ->description('Sin foto: se ven con una inicial en la venta y en el menú')
            ->descriptionIcon('heroicon-m-camera')
            ->color('warning');
    }
}
