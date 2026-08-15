<?php

declare(strict_types=1);

namespace App\Filament\Resources\GruposModificador\Pages;

use App\Filament\Resources\GruposModificador\GrupoModificadorResource;
use Filament\Resources\Pages\CreateRecord;

class CreateGrupoModificador extends CreateRecord
{
    protected static string $resource = GrupoModificadorResource::class;
}
