<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tiendas\Pages;

use App\Filament\Resources\Tiendas\TiendaResource;
use App\Models\Tienda;
use App\Services\Venta\SiguienteCorrelativoService;
use Filament\Resources\Pages\CreateRecord;

class CreateTienda extends CreateRecord
{
    protected static string $resource = TiendaResource::class;

    /**
     * Una tienda recién creada tiene que poder VENDER.
     *
     * Sin correlativos la caja abre, el total se calcula y al confirmar sale
     * "la tienda no tiene configurado el correlativo de Ticket interno". Ese
     * hueco ya se tapó una vez del lado del seeder; crear la sucursal desde el
     * panel es la otra puerta, y tiene que dejarla en el mismo estado (§11).
     */
    protected function afterCreate(): void
    {
        /** @var Tienda $tienda */
        $tienda = $this->record;

        app(SiguienteCorrelativoService::class)->configurarTodos($tienda);
    }
}
