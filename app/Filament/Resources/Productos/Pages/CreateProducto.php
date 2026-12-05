<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Resources\Productos\Schemas\ProductoForm;
use App\Models\Producto;
use App\Models\Tienda;
use App\Services\Catalogo\GuardarImagenesService;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateProducto extends CreateRecord
{
    protected static string $resource = ProductoResource::class;

    protected static ?string $title = 'Nuevo producto';

    public function getBreadcrumb(): string
    {
        return 'Nuevo';
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('Guardar producto');
    }

    /**
     * Cargar el catálogo es cargar cuarenta productos seguidos: el segundo
     * botón deja el formulario listo para el siguiente.
     */
    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->label('Guardar y cargar otro');
    }

    /**
     * D7: el valor inicial de "publicar en el menú" lo decide la tienda, no un
     * default fijo del código. En una cafetería todo lo que entra al menú es
     * público; en una perfumería la dueña publica uno por uno.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (! array_key_exists('publicar_en_catalogo', $data) || $data['publicar_en_catalogo'] === null) {
            $data['publicar_en_catalogo'] = (bool) Tienda::query()->value('catalogo_publicar_por_defecto');
        }

        return $data;
    }

    protected function afterCreate(): void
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

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('edit', ['record' => $this->record]);
    }
}
