<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\Pages;

use App\Filament\Resources\CajaSesiones\CajaSesionResource;
use Filament\Resources\Pages\ListRecords;

class ListCajaSesiones extends ListRecords
{
    protected static string $resource = CajaSesionResource::class;

    /**
     * Sin acción de crear: el turno se abre desde la pantalla de venta, que es
     * donde está la cajera con el fondo en la mano (§11).
     */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
