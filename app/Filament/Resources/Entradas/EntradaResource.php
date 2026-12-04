<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas;

use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Entradas\Pages\ListEntradas;
use App\Filament\Resources\Entradas\Pages\ViewEntrada;
use App\Filament\Resources\Entradas\Schemas\EntradaForm;
use App\Filament\Resources\Entradas\Schemas\EntradaInfolist;
use App\Filament\Resources\Entradas\Tables\EntradasTable;
use App\Models\Entrada;
use App\Support\Negocio;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Entradas de mercadería (13-oct-2026): "llegó el camión".
 *
 * Se crean y se anulan; NO se editan (§9.D4). Una entrada mal cargada se anula
 * con motivo y se vuelve a cargar: así el kardex cuenta lo que pasó, incluido
 * el error.
 */
class EntradaResource extends Resource
{
    protected static ?string $model = Entrada::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static ?string $recordTitleAttribute = 'numero';

    protected static ?string $modelLabel = 'Entrada';

    protected static ?string $pluralModelLabel = 'Entradas';

    protected static ?int $navigationSort = 1;

    /**
     * Módulo de la abarrotería: la cafetería no lleva existencias (C1).
     */
    public static function shouldRegisterNavigation(): bool
    {
        return Negocio::actual()->usa('inventario');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Inventario';
    }

    public static function getNavigationLabel(): string
    {
        return 'Entradas de mercadería';
    }

    public static function getBreadcrumb(): string
    {
        return 'Entradas';
    }

    public static function form(Schema $schema): Schema
    {
        return EntradaForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return EntradaInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EntradasTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['usuario:id,name']);
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListEntradas::route('/'),
            'create' => CreateEntrada::route('/registrar'),
            'view'   => ViewEntrada::route('/{record}'),
        ];
    }

    public static function canEdit(mixed $record): bool
    {
        return false;
    }

    public static function canDelete(mixed $record): bool
    {
        return false;
    }
}
