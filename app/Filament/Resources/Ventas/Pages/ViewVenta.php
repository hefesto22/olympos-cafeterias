<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Pages;

use App\Enums\EstadoVenta;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\Venta;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewVenta extends ViewRecord
{
    protected static string $resource = VentaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('imprimir')
                ->label('Reimprimir ticket')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(function (): bool {
                    /** @var Venta $venta */
                    $venta = $this->getRecord();

                    return $venta->estado !== EstadoVenta::Borrador;
                })
                ->dispatch('imprimir-documento', fn (): array => [
                    'url' => route('venta.ticket', $this->getRecord()),
                ]),
        ];
    }
}
