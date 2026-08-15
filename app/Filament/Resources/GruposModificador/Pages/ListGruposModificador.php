<?php

declare(strict_types=1);

namespace App\Filament\Resources\GruposModificador\Pages;

use App\Filament\Resources\GruposModificador\GrupoModificadorResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListGruposModificador extends ListRecords
{
    protected static string $resource = GrupoModificadorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nuevo grupo de extras'),
        ];
    }
}
