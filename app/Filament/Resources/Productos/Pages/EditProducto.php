<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Productos\Actions\DuplicarProductoAction;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Resources\Productos\Schemas\ProductoForm;
use App\Models\Producto;
use App\Services\Catalogo\GuardarImagenesService;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use App\Services\Catalogo\SurtidoService;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Livewire\Attributes\Url;

class EditProducto extends EditRecord
{
    protected static string $resource = ProductoResource::class;

    /** Los precios, las presentaciones y la caja surtida se guardan juntos o nada. */
    protected ?bool $hasDatabaseTransactions = true;

    protected function getHeaderActions(): array
    {
        return [
            DuplicarProductoAction::make(),
            DeleteAction::make(),
        ];
    }

    /**
     * «Guardar y hacer otro tamaño» (6-dic-2026) llega con ?otro_tamano=1 y
     * abre «Duplicar» en la MISMA carga. Con ?action=duplicar Filament lo
     * abría en una segunda llamada que competía con la que trae las fotos, y
     * el modal quedaba abierto pero vacío.
     */
    #[Url(as: 'otro_tamano', except: false)]
    public bool $otroTamano = false;

    public function mount(int|string $record): void
    {
        parent::mount($record);

        if (! $this->otroTamano) {
            return;
        }

        // Se apaga al abrirlo: recargar la página no lo vuelve a abrir.
        $this->otroTamano = false;
        // En mount las acciones de la cabecera todavía no están armadas: se
        // arman para abrir esta, y se sueltan para que Filament las arme como
        // siempre (si no, salían dos veces «Duplicar» y «Borrar»).
        $this->cacheTraitActions();
        $this->mountAction('duplicar');
        $this->cachedHeaderActions = [];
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

        /*
         * Todo o nada (6-dic-2026): si el código de la caja surtida ya lo
         * tiene otro producto, no queda el producto a medias. La página
         * corre en transacción y se deshace con el aviso.
         */
        try {
            // Con el código del producto puesto en la principal (5-dic-2026).
            /** @var array<int, mixed> $matriz */
            $matriz = ProductoForm::matrizParaGuardar((array) $this->data);

            app(GuardarMatrizVariantesService::class)->guardar($producto, $matriz);

            // La caja surtida como producto aparte: qué trae.
            if ((bool) ($this->data['es_surtido'] ?? false)) {
                /** @var array<int|string, mixed> $componentes */
                $componentes = (array) ($this->data['componentes'] ?? []);

                app(SurtidoService::class)->guardarDeProducto($producto, $componentes);
            } else {
                // La caja surtida de un producto con sabores.
                $caja = ProductoForm::cajaSurtidaDe((array) $this->data);

                app(SurtidoService::class)->guardarCajaDelProducto($producto, $caja['activa'], $caja['codigo'], $caja['precio'], $caja['trae']);
            }
        } catch (GrupoOlympoException $e) {
            Notification::make()->title('No se guardó el producto')->body($e->getMessage())->danger()->persistent()->send();

            $this->halt(shouldRollbackDatabaseTransaction: true);
        }

        /** @var array<int, string> $fotos */
        $fotos = $this->data['fotos'] ?? [];

        app(GuardarImagenesService::class)->sincronizar($producto, $fotos, $producto->nombre);
    }
}
