<?php

declare(strict_types=1);

namespace App\Filament\Resources\TiposProducto\Pages;

use App\Filament\Resources\TiposProducto\TipoProductoResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditTipoProducto extends EditRecord
{
    protected static string $resource = TipoProductoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
