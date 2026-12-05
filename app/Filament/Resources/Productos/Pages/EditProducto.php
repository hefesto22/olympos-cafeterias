<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Resources\Productos\Schemas\ProductoForm;
use App\Models\Producto;
use App\Services\Catalogo\GuardarImagenesService;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditProducto extends EditRecord
{
    protected static string $resource = ProductoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Producto $producto */
        $producto = $this->record;

        return ProductoForm::estadoDesde($data, $producto);
    }

    protected function afterSave(): void
    {
        /** @var Producto $producto */
        $producto = $this->record;

        // Con el código del producto puesto en la principal (5-dic-2026).
        /** @var array<int, mixed> $matriz */
        $matriz = ProductoForm::matrizParaGuardar((array) $this->data);

        app(GuardarMatrizVariantesService::class)->guardar($producto, $matriz);

        /** @var array<int, string> $fotos */
        $fotos = $this->data['fotos'] ?? [];

        app(GuardarImagenesService::class)->sincronizar($producto, $fotos, $producto->nombre);
    }
}
