<?php

declare(strict_types=1);

namespace App\Filament\Resources\Marcas;

use App\Filament\Resources\Marcas\Pages\ManageMarcas;
use App\Models\Marca;
use App\Support\Mayusculas;
use App\Support\Negocio;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

/**
 * Marcas del catálogo.
 *
 * En una cafetería casi no se usan; en una perfumería son la mitad del
 * catálogo. Por eso existen desde el día uno y por eso el formulario cabe en
 * un modal: se cargan de a una, cuando aparecen, sin salir del listado.
 */
class MarcaResource extends Resource
{
    protected static ?string $model = Marca::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Marca';

    protected static ?string $pluralModelLabel = 'Marcas';

    protected static ?int $navigationSort = 3;

    /**
     * El súper no usa marcas (5-dic-2026): ni en el menú ni por URL.
     */
    public static function shouldRegisterNavigation(): bool
    {
        return Negocio::actual()->usa('marcas') && parent::shouldRegisterNavigation();
    }

    public static function canAccess(): bool
    {
        return Negocio::actual()->usa('marcas') && parent::canAccess();
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        return 'Marcas';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('nombre')
                ->extraInputAttributes(fn (): array => Mayusculas::estilo(), merge: true)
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
                ->helperText('Se genera solo desde el nombre. Cambialo únicamente si sabés por qué.')
                ->columnSpanFull(),

            Toggle::make('activa')
                ->label('Marca activa')
                ->default(true)
                ->onColor('success')
                ->offColor('danger')
                ->helperText('Una marca inactiva deja de ofrecerse al cargar productos, pero los que ya la tienen no cambian.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Marca')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),
                TextColumn::make('productos_count')
                    ->label('Productos')
                    ->counts('productos')
                    ->alignCenter()
                    ->badge(),
                IconColumn::make('activa')
                    ->label('Activa')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('nombre')
            ->filters([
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

    public static function getPages(): array
    {
        return [
            'index' => ManageMarcas::route('/'),
        ];
    }
}
