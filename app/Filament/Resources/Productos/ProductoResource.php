<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos;

use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Filament\Resources\Productos\Pages\ImportarProductos;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Filament\Resources\Productos\Schemas\ProductoForm;
use App\Filament\Resources\Productos\Tables\ProductosTable;
use App\Models\Producto;
use App\Support\Negocio;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductoResource extends Resource
{
    protected static ?string $model = Producto::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Producto';

    protected static ?string $pluralModelLabel = 'Productos';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Catálogo';
    }

    public static function getNavigationLabel(): string
    {
        // Explícito: Str::headline produciría "Productos" por suerte, pero en
        // otros Resources del proyecto inventa cosas como "Formas De Pago".
        return Negocio::actual()->texto('productos');
    }

    public static function getBreadcrumb(): string
    {
        return 'Productos';
    }

    public static function form(Schema $schema): Schema
    {
        return ProductoForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductosTable::configure($table);
    }

    /**
     * Eager loading con columnas nombradas (§10.6). Sin esto, el listado del
     * menú hace un query por producto para el tipo, otro para la categoría y
     * otro para las variantes: con 60 productos son 180 queries.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'tipoProducto:id,nombre',
            'categoria:id,nombre',
            'variantes:id,producto_id,precio_venta,nombre_variante,variante_base_id,factor_base,ganancia,tasa_isv,costo,activo,se_vende,se_compra',
            'variantes.existencias:id,variante_id,cantidad,costo_promedio',
            'variantes.codigoPrincipal:id,variante_id,codigo',
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index'    => ListProductos::route('/'),
            'create'   => CreateProducto::route('/create'),
            'importar' => ImportarProductos::route('/importar'),
            'edit'     => EditProducto::route('/{record}/edit'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['nombre', 'descripcion'];
    }
}
