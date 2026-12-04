<?php

declare(strict_types=1);

namespace App\Filament\Resources\Categorias;

use App\Filament\Resources\Categorias\Pages\ManageCategorias;
use App\Models\Categoria;
use App\Support\Negocio;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Categorías del menú.
 *
 * Son las secciones que la clienta ve —"Café espresso", "Repostería"— y el
 * orden en que aparecen tanto en la pantalla de venta como en la vitrina
 * pública. Es la pantalla de configuración que la dueña más toca, porque el
 * menú se reorganiza cada temporada.
 *
 * ── Desactivar no es borrar ──────────────────────────────────────────────
 * El perfil de cafetería deja "Cervezas y vinos" creada pero apagada (C5).
 * Una categoría inactiva desaparece de la venta y del menú, pero los
 * productos que cuelgan de ella conservan su histórico y sus ventas.
 */
class CategoriaResource extends Resource
{
    protected static ?string $model = Categoria::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Categoría';

    protected static ?string $pluralModelLabel = 'Categorías';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Catálogo';
    }

    public static function getNavigationLabel(): string
    {
        return 'Categorías';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('nombre')
                ->label('Nombre')
                ->required()
                ->maxLength(255)
                ->live(onBlur: true)
                ->afterStateUpdated(fn (?string $state, Set $set) => $set('slug', Str::slug((string) $state)))
                ->columnSpanFull(),

            TextInput::make('slug')
                ->label('Slug')
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true)
                ->helperText('Va en la URL del menú público. Cambiarlo rompe los enlaces que ya se compartieron.')
                ->columnSpanFull(),

            Select::make('parent_id')
                ->label('Depende de')
                ->options(function (?Categoria $record): array {
                    $query = Categoria::query()->orderBy('orden');

                    // Una categoría no puede ser su propia madre: el árbol
                    // quedaría en un ciclo y el menú no terminaría de armarse.
                    if ($record instanceof Categoria) {
                        $query->whereKeyNot($record->getKey());
                    }

                    return $query->pluck('nombre', 'id')->all();
                })
                ->searchable()
                ->placeholder('Ninguna — es una sección principal')
                ->helperText('Dejala vacía para que sea una sección de primer nivel.'),

            TextInput::make('orden')
                ->label('Orden en el menú')
                ->numeric()
                ->default(0)
                ->minValue(0)
                ->required()
                ->helperText('Menor primero. Es el orden en que la clienta las ve.'),

            /*
             * Ganancia sobre el costo para sugerir el precio (3-dic-2026). Solo
             * donde hay inventario: sin costo de compra no hay qué sugerir.
             */
            TextInput::make('ganancia')
                ->label('Ganancia sobre el costo')
                ->numeric()
                ->minValue(0)
                ->maxValue(1000)
                ->suffix('%')
                ->placeholder('Sin sugerencia')
                ->helperText('20 % → costo L 100, precio L 120 más ISV. Sugiere el precio de todos sus productos.')
                ->visible(fn (): bool => Negocio::actual()->usa('inventario')),

            Toggle::make('activa')
                ->label('Categoría activa')
                ->default(true)
                ->onColor('success')
                ->offColor('danger')
                ->helperText('Apagada desaparece de la venta y del menú público. Los productos conservan su histórico.')
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Categoría')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (Categoria $record): ?string => $record->parent?->nombre === null
                        ? null
                        : 'dentro de '.$record->parent->nombre),
                TextColumn::make('productos_count')
                    ->label('Productos')
                    ->counts('productos')
                    ->alignCenter()
                    ->badge(),
                TextColumn::make('orden')
                    ->label('Orden')
                    ->alignCenter()
                    ->sortable(),
                IconColumn::make('activa')
                    ->label('Activa')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('orden')
            ->reorderable('orden')
            ->filters([
                SelectFilter::make('parent_id')
                    ->label('Sección')
                    ->relationship('parent', 'nombre')
                    ->preload(),
                TernaryFilter::make('activa')->label('Activa'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    /**
     * Eager loading con columnas nombradas (§10.6): sin esto el listado hace
     * un query por fila solo para mostrar el nombre de la categoría madre.
     */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('parent:id,nombre');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCategorias::route('/'),
        ];
    }
}
