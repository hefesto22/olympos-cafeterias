<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Resources\Productos\Schemas\ProductoForm;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Services\Catalogo\AltaDeProductoService;
use App\Services\Catalogo\GuardarImagenesService;
use App\Services\Catalogo\GuardarMatrizVariantesService;
use App\Services\Catalogo\SurtidoService;
use App\Support\Negocio;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateProducto extends CreateRecord
{
    protected static string $resource = ProductoResource::class;

    /** Los precios, las presentaciones y la caja surtida se guardan juntos o nada. */
    protected ?bool $hasDatabaseTransactions = true;

    protected static ?string $title = 'Nuevo producto';

    /** «Guardar y hacer otro tamaño»: al llegar a la edición abre «Duplicar». */
    protected bool $hacerOtroTamano = false;

    /** Desde «Nuevo combo» de la lista (14-dic-2026). */
    public bool $esCombo = false;

    public function getBreadcrumb(): string
    {
        return $this->esCombo ? 'Nuevo combo' : 'Nuevo';
    }

    public function getTitle(): string
    {
        return $this->esCombo ? 'Nuevo combo' : 'Nuevo producto';
    }

    /**
     * 6-dic-2026: en el súper el producto nuevo ya nace como abarrote, con los
     * sabores y las presentaciones a la vista. Es el mismo camino que elegir
     * el tipo a mano: arma la tabla con la unidad marcada.
     */
    protected function afterFill(): void
    {
        // 14-dic-2026: el combo tiene su botón en la lista; ya no es un tipo
        // que se elige arriba del producto.
        $combo = request()->boolean('combo') ? app(AltaDeProductoService::class)->tipoDeCombo() : null;
        $this->esCombo = $combo !== null;

        $this->ponerTipo($combo ?? $this->tipoPorSlug(Negocio::actual()->tipoPorDefecto()));
    }

    /**
     * «Se vende por libra» / «Se vende por unidad» (14-dic-2026): el enlace
     * debajo de las presentaciones. Es otro tipo de producto, así que solo
     * se cambia al crear, y solo a una forma de las del negocio.
     */
    public function cambiarTipo(string $slug): void
    {
        if (! in_array($slug, Negocio::actual()->altaRapida(), true)) {
            return;
        }

        $this->ponerTipo($this->tipoPorSlug($slug));
    }

    private function tipoPorSlug(?string $slug): ?int
    {
        $tipo = $slug === null ? null : TipoProducto::query()->where('slug', $slug)->where('activo', true)->value('id');

        return is_numeric($tipo) ? (int) $tipo : null;
    }

    /**
     * El mismo camino que elegir el tipo a mano: arma la tabla con la unidad
     * marcada.
     */
    private function ponerTipo(?int $tipo): void
    {
        if ($tipo === null) {
            return;
        }

        $campo = $this->form->getComponent(
            static fn (mixed $componente): bool => $componente instanceof Select && $componente->getName() === 'tipo_producto_id',
            // En el súper el selector va escondido: el tipo lo pone la página.
            withHidden: true,
        );

        if ($campo instanceof Select) {
            $campo->state($tipo);
            $campo->callAfterStateUpdated();
        }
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
     * 6-dic-2026: la PAJILLA, el MEDIO LITRO y el LITRO son productos aparte,
     * con los mismos sabores y presentaciones. El segundo botón guarda y abre
     * «Otro tamaño»: solo se cambian los precios y se escanean los códigos.
     *
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        $acciones = parent::getFormActions();

        if (Negocio::actual()->usa('inventario')) {
            array_splice($acciones, 1, 0, [
                Action::make('crearOtroTamano')
                    ->label('Guardar y hacer otro tamaño')
                    ->color('gray')
                    ->action('crearOtroTamano'),
            ]);
        }

        return $acciones;
    }

    public function crearOtroTamano(): void
    {
        $this->hacerOtroTamano = true;

        $this->create();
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

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('edit', [
            'record' => $this->record,
            // La edición abre «Duplicar» al cargar (EditProducto::mount).
            ...($this->hacerOtroTamano ? ['otro_tamano' => 1] : []),
        ]);
    }
}
