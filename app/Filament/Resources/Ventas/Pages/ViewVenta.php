<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Pages;

use App\Enums\EstadoVenta;
use App\Filament\Resources\Ventas\Actions\AnularVentaAction;
use App\Filament\Resources\Ventas\Actions\CorregirPagoAction;
use App\Filament\Resources\Ventas\Actions\DevolverVentaAction;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\Venta;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewVenta extends ViewRecord
{
    protected static string $resource = VentaResource::class;

    /**
     * Acciones DIRECTAS y no dentro de un ActionGroup: en la cabecera de una
     * página, el grupo no le pasa el `$record` a sus acciones y quedan
     * invisibles (§9.A1).
     */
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

            // El detalle es donde se confirma que ES esa venta (qué se llevó,
            // cómo pagó) antes de anularla: el botón tiene que estar acá.
            // Devolver parte (4-dic-2026). Anular es para la venta entera.
            DevolverVentaAction::make(),

            CorregirPagoAction::make(),

            AnularVentaAction::make()->label('Anular venta'),
        ];
    }
}
