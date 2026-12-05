<?php

declare(strict_types=1);

namespace App\Filament\Resources\Creditos\Pages;

use App\Filament\Resources\Creditos\CreditoResource;
use Filament\Resources\Pages\ListRecords;

class ListCreditos extends ListRecords
{
    protected static string $resource = CreditoResource::class;

    public function getSubheading(): string
    {
        return 'Lo fiado en la caja y lo que han abonado. El abono en efectivo entra a la caja de tu turno.';
    }
}
