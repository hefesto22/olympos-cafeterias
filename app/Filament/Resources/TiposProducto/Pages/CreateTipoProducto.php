<?php

declare(strict_types=1);

namespace App\Filament\Resources\TiposProducto\Pages;

use App\Filament\Resources\TiposProducto\TipoProductoResource;
use Filament\Resources\Pages\CreateRecord;

class CreateTipoProducto extends CreateRecord
{
    protected static string $resource = TipoProductoResource::class;
}
