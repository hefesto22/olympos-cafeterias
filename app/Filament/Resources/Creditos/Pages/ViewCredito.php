<?php

declare(strict_types=1);

namespace App\Filament\Resources\Creditos\Pages;

use App\Filament\Resources\Creditos\Actions\AbonarAction;
use App\Filament\Resources\Creditos\CreditoResource;
use Filament\Resources\Pages\ViewRecord;

class ViewCredito extends ViewRecord
{
    protected static string $resource = CreditoResource::class;

    public function getTitle(): string
    {
        return 'Estado de cuenta';
    }

    protected function getHeaderActions(): array
    {
        // Directa, no dentro de un ActionGroup: en la cabecera el grupo no
        // recibe el $record (§9.A1).
        return [
            AbonarAction::make(),
        ];
    }
}
