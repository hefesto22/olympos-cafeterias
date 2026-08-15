<?php

declare(strict_types=1);

namespace App\Filament\Resources\TiposProducto\Pages;

use App\Filament\Resources\TiposProducto\TipoProductoResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTiposProducto extends ListRecords
{
    protected static string $resource = TipoProductoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nuevo tipo'),
        ];
    }
}
