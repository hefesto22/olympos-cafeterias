<?php

declare(strict_types=1);

namespace App\Filament\Resources\Marcas\Pages;

use App\Filament\Resources\Marcas\MarcaResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

/**
 * ManageRecords y no List + Create + Edit: el formulario tiene tres campos y
 * se abre en un modal. Mandar a la dueña a otra pantalla para escribir un
 * nombre y volver es una vuelta que no compra nada.
 */
class ManageMarcas extends ManageRecords
{
    protected static string $resource = MarcaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nueva marca'),
        ];
    }
}
