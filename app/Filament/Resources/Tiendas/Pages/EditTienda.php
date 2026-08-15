<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tiendas\Pages;

use App\Filament\Resources\Tiendas\TiendaResource;
use Filament\Resources\Pages\EditRecord;

class EditTienda extends EditRecord
{
    protected static string $resource = TiendaResource::class;

    /*
     * Sin DeleteAction: una tienda tiene ventas, correlativos y cajas
     * colgando. Se desactiva desde la pestaña Estado, no se borra.
     */
}
