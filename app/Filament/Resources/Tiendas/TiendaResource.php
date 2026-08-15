<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tiendas;

use App\Filament\Resources\Tiendas\Pages\CreateTienda;
use App\Filament\Resources\Tiendas\Pages\EditTienda;
use App\Filament\Resources\Tiendas\Pages\ListTiendas;
use App\Filament\Resources\Tiendas\Schemas\TiendaForm;
use App\Filament\Resources\Tiendas\Tables\TiendasTable;
use App\Models\Tienda;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Sucursales (ADR-0002).
 *
 * NO son tenants: son jerarquía de negocio. El catálogo y los precios son
 * globales a la instalación; lo que es por tienda son las ventas, las cajas,
 * los correlativos y la configuración fiscal.
 *
 * Acá se toca lo que cambia con la realidad de cada local: el RTN que va en
 * el ticket, el ancho del papel de SU impresora, si el menú público está
 * encendido y si el CAI ya lo emitió el SAR.
 */
class TiendaResource extends Resource
{
    protected static ?string $model = Tienda::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Tienda';

    protected static ?string $pluralModelLabel = 'Tiendas';

    protected static ?int $navigationSort = 5;

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        return 'Tiendas y sucursales';
    }

    public static function getBreadcrumb(): string
    {
        return 'Tiendas';
    }

    public static function form(Schema $schema): Schema
    {
        return TiendaForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TiendasTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListTiendas::route('/'),
            'create' => CreateTienda::route('/create'),
            'edit'   => EditTienda::route('/{record}/edit'),
        ];
    }
}
