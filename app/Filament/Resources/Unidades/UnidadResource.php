<?php

declare(strict_types=1);

namespace App\Filament\Resources\Unidades;

use App\Filament\Resources\Unidades\Pages\ManageUnidades;
use App\Models\Unidad;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Unidades de medida: unidad, onza, libra, litro.
 *
 * La abreviatura NO se pone en mayúsculas (§10.4): "ml" y "ML" no son lo
 * mismo para nadie que lea una etiqueta, y "mL" es lo correcto en algunos
 * casos. El casing lo decide quien la escribe.
 */
class UnidadResource extends Resource
{
    protected static ?string $model = Unidad::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Unidad';

    protected static ?string $pluralModelLabel = 'Unidades';

    protected static ?int $navigationSort = 4;

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        return 'Unidades de medida';
    }

    public static function getBreadcrumb(): string
    {
        return 'Unidades';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('nombre')
                ->label('Nombre')
                ->required()
                ->maxLength(255)
                ->placeholder('Onza líquida'),

            TextInput::make('abreviatura')
                ->label('Abreviatura')
                ->required()
                ->maxLength(10)
                ->placeholder('oz')
                ->helperText('Tal cual se escribe: "ml", "gr", "oz". No se convierte a mayúsculas.'),

            Toggle::make('permite_fraccion')
                ->label('Se vende con decimales')
                ->helperText('Encendido, la cajera puede cobrar 1.5 de esta unidad (libra, kilo). Apagado, solo enteros. Cambiarlo no toca las ventas ya hechas.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Unidad')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),
                TextColumn::make('abreviatura')
                    ->label('Abreviatura')
                    ->badge()
                    ->color('gray'),
                IconColumn::make('permite_fraccion')
                    ->label('Decimales')
                    ->boolean()
                    ->alignCenter(),
                TextColumn::make('productos_count')
                    ->label('Productos')
                    ->counts('productos')
                    ->alignCenter()
                    ->badge(),
            ])
            ->defaultSort('nombre')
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
            'index' => ManageUnidades::route('/'),
        ];
    }
}
