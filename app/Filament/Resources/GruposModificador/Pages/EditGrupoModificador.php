<?php

declare(strict_types=1);

namespace App\Filament\Resources\GruposModificador\Pages;

use App\Filament\Resources\GruposModificador\GrupoModificadorResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditGrupoModificador extends EditRecord
{
    protected static string $resource = GrupoModificadorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
