<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Pages;

use App\Filament\Resources\Ventas\VentaResource;
use App\Filament\Widgets\VentasDelDiaWidget;
use Filament\Resources\Pages\ListRecords;

class ListVentas extends ListRecords
{
    protected static string $resource = VentaResource::class;

    /**
     * Sin acción de crear: las ventas nacen en la pantalla de venta, que es la
     * única puerta que las escribe (§11).
     */
    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            VentasDelDiaWidget::class,
        ];
    }
}
