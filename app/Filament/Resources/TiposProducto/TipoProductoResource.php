<?php

declare(strict_types=1);

namespace App\Filament\Resources\TiposProducto;

use App\Filament\Resources\TiposProducto\Pages\CreateTipoProducto;
use App\Filament\Resources\TiposProducto\Pages\EditTipoProducto;
use App\Filament\Resources\TiposProducto\Pages\ListTiposProducto;
use App\Filament\Resources\TiposProducto\Schemas\TipoProductoForm;
use App\Filament\Resources\TiposProducto\Tables\TiposProductoTable;
use App\Models\TipoProducto;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Tipos de producto y sus atributos (ADR-0003).
 *
 * Es la pieza que hace universal al catálogo: en vez de columnas de rubro en
 * `productos` (§1.1 las prohíbe), cada tipo declara qué atributos tiene y
 * cuáles de esos multiplican el inventario en variantes.
 *
 * "Bebida caliente" declara Tamaño (genera variante) y Origen del grano
 * (informativo). Una perfumería declararía Volumen y Concentración sin tocar
 * una línea de código.
 *
 * ── Se configura poco y se rompe caro ────────────────────────────────────
 * Quitar un valor de atributo que ya generó variantes vendidas deja huérfanas
 * esas variantes. Por eso esta pantalla vive en Configuración y no en
 * Catálogo: no es de uso diario.
 */
class TipoProductoResource extends Resource
{
    protected static ?string $model = TipoProducto::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquaresPlus;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Tipo de producto';

    protected static ?string $pluralModelLabel = 'Tipos de producto';

    // Sin esto Filament titula con mayúscula cada palabra (14-oct-2026).
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        return 'Tipos de producto';
    }

    public static function getBreadcrumb(): string
    {
        return 'Tipos';
    }

    public static function form(Schema $schema): Schema
    {
        return TipoProductoForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TiposProductoTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('atributos:id,tipo_producto_id,nombre,genera_variante');
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListTiposProducto::route('/'),
            'create' => CreateTipoProducto::route('/create'),
            'edit'   => EditTipoProducto::route('/{record}/edit'),
        ];
    }
}
