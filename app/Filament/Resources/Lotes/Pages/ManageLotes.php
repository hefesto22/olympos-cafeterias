<?php

declare(strict_types=1);

namespace App\Filament\Resources\Lotes\Pages;

use App\Filament\Resources\Lotes\LoteResource;
use Filament\Resources\Pages\ManageRecords;

/**
 * Los lotes no se crean a mano: nacen de una entrada (4-dic-2026).
 */
class ManageLotes extends ManageRecords
{
    protected static string $resource = LoteResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
