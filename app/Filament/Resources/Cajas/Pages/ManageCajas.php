<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cajas\Pages;

use App\Filament\Resources\Cajas\CajaResource;
use App\Models\Tienda;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCajas extends ManageRecords
{
    protected static string $resource = CajaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nueva caja')
                // Instalación de una sola tienda (§8.1): la caja es de la activa.
                ->mutateDataUsing(function (array $data): array {
                    $data['tienda_id'] = Tienda::query()->activas()->orderBy('id')->value('id');

                    return $data;
                }),
        ];
    }
}
