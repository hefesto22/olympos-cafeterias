<?php

declare(strict_types=1);

namespace App\Filament\Resources\Devoluciones\Pages;

use App\Filament\Resources\Devoluciones\DevolucionResource;
use Filament\Resources\Pages\ManageRecords;

/**
 * Las devoluciones se hacen desde la venta, no desde acá (4-dic-2026).
 */
class ManageDevoluciones extends ManageRecords
{
    protected static string $resource = DevolucionResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
