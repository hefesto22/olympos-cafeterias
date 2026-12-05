<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\Pages;

use App\Enums\EstadoCajaSesion;
use App\Filament\Resources\CajaSesiones\Actions\CerrarTurnoAction;
use App\Filament\Resources\CajaSesiones\Actions\RevisarCajaAction;
use App\Filament\Resources\CajaSesiones\CajaSesionResource;
use App\Models\CajaSesion;
use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;

class ViewCajaSesion extends ViewRecord
{
    protected static string $resource = CajaSesionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('imprimir')
                ->label('Imprimir corte')
                ->icon('heroicon-o-printer')
                ->color('gray')
                ->visible(function (): bool {
                    /** @var CajaSesion $sesion */
                    $sesion = $this->getRecord();

                    return $sesion->estado === EstadoCajaSesion::Cerrada;
                })
                ->dispatch('imprimir-documento', fn (): array => [
                    'url' => route('caja.corte', $this->getRecord()),
                ]),

            // Se cerró solo a las 11:59 p. m. (4-dic-2026).
            RevisarCajaAction::make(),
            CerrarTurnoAction::make(),
        ];
    }
}
