<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\Reportes\ReporteDeMenuService;
use BezhanSalleh\FilamentShield\Traits\HasWidgetShield;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

/**
 * Lo que se mueve, de un vistazo.
 *
 * Siete días y no un mes: lo que se vende cambia con la temporada, y un mes
 * promedia justo el cambio que la dueña querría ver. Cinco filas y no quince:
 * un tablero se mira tres segundos.
 *
 * El detalle completo —margen incluido— vive en Reportes del menú. Acá va
 * solo lo que se movió, que es lo que se mira de reojo entre pedidos.
 */
class MasVendidosDeLaSemanaWidget extends Widget
{
    use HasWidgetShield;

    protected string $view = 'filament.widgets.mas-vendidos-de-la-semana';

    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    /**
     * @return array<int, array{descripcion: string, unidades: string, total: string, margen: string}>
     */
    public function masVendidos(): array
    {
        $hasta = Carbon::today()->toDateString();
        $desde = Carbon::today()->subDays(6)->toDateString();

        return array_slice(
            app(ReporteDeMenuService::class)->masVendidos($desde, $hasta, 5),
            0,
            5,
        );
    }
}
