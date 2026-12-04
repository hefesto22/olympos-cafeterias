<?php

declare(strict_types=1);

namespace App\Filament\Resources\Kardex\Pages;

use App\Filament\Resources\Kardex\KardexResource;
use Filament\Resources\Pages\ListRecords;

class ListKardex extends ListRecords
{
    protected static string $resource = KardexResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
