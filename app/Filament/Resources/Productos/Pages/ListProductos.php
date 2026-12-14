<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Filament\Resources\Productos\ProductoResource;
use App\Models\Producto;
use App\Services\Catalogo\AltaDeProductoService;
use App\Support\Negocio;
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
            // 14-dic-2026: el combo sale de acá, no de un tipo en el formulario.
            Action::make('nuevoCombo')
                ->label('Nuevo combo')
                ->icon('heroicon-o-squares-plus')
                ->color('gray')
                ->url(ProductoResource::getUrl('create', ['combo' => 1]))
                ->visible(fn (): bool => Negocio::actual()->tipoPorDefecto() !== null
                    && app(AltaDeProductoService::class)->tipoDeCombo() !== null
                    && auth()->user()?->can('create', Producto::class) === true),
            CreateAction::make()->label('Nuevo producto'),
        ];
    }
}
