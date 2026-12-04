<?php

declare(strict_types=1);

namespace App\Filament\Resources\GruposModificador;

use App\Filament\Resources\GruposModificador\Pages\CreateGrupoModificador;
use App\Filament\Resources\GruposModificador\Pages\EditGrupoModificador;
use App\Filament\Resources\GruposModificador\Pages\ListGruposModificador;
use App\Filament\Resources\GruposModificador\Schemas\GrupoModificadorForm;
use App\Filament\Resources\GruposModificador\Tables\GruposModificadorTable;
use App\Models\GrupoModificador;
use App\Support\Negocio;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Grupos de modificadores (D5) — los "extras" de la pantalla de venta.
 *
 * "Tipo de leche", "Extras", "Preparación". Es la pantalla que la dueña
 * vuelve a abrir cada vez que sube el precio de la leche de almendra, así
 * que las opciones se editan EN LÍNEA, sin entrar a cada una.
 *
 * ── Cuelgan del TIPO, no del producto ────────────────────────────────────
 * Un grupo se engancha una vez a `bebida-caliente` y lo heredan los 30 cafés
 * del menú. Enganchar extras producto por producto es lo que hace que un
 * catálogo de 200 ítems sea inmantenible — y es exactamente lo que D5 evita.
 */
class GrupoModificadorResource extends Resource
{
    protected static ?string $model = GrupoModificador::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Grupo de extras';

    protected static ?string $pluralModelLabel = 'Grupos de extras';

    // Sin esto Filament titula con mayúscula cada palabra (14-oct-2026).
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 2;

    /**
     * Shot extra, leche de almendra: es un módulo de la cafetería. En una
     * abarrotería no hay nada que modificar en una libra de frijol, y un menú
     * que no se usa confunde a quien carga los productos.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return Negocio::actual()->usa('modificadores');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        // Explícito: Str::headline produciría "Grupos Modificador".
        return 'Extras y modificadores';
    }

    public static function getBreadcrumb(): string
    {
        return 'Extras';
    }

    public static function form(Schema $schema): Schema
    {
        return GrupoModificadorForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return GruposModificadorTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('tiposProducto:id,nombre');
    }

    public static function getPages(): array
    {
        return [
            'index'  => ListGruposModificador::route('/'),
            'create' => CreateGrupoModificador::route('/create'),
            'edit'   => EditGrupoModificador::route('/{record}/edit'),
        ];
    }
}
