<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Filament\Resources\Productos\ProductoResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProductos extends ListRecords
{
    protected static string $resource = ProductoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // 11-dic-2026: la primera carga del catálogo, de un solo jalón.
            Action::make('importar')
                ->label('Importar desde Excel')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->url(ProductoResource::getUrl('importar'))
                ->visible(fn (): bool => ImportarProductos::canAccess()),
            CreateAction::make()->label('Nuevo producto'),
        ];
    }
}
