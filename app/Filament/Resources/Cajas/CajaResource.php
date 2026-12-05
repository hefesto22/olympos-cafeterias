<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cajas;

use App\Filament\Resources\Cajas\Pages\ManageCajas;
use App\Models\Caja;
use App\Models\CajaSesion;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Los puestos de cobro (5-dic-2026): "Caja 1", "Caja 2"…
 *
 * Cada caja tiene su propio cajón, su turno y su corte. Una tienda nace con
 * "Caja 1"; cuando crece, la dueña agrega las demás acá. No se borran —sus
 * turnos quedan en el histórico—: se desactivan.
 */
class CajaResource extends Resource
{
    protected static ?string $model = Caja::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedComputerDesktop;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Caja';

    protected static ?string $pluralModelLabel = 'Cajas';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        return 'Cajas';
    }

    public static function getBreadcrumb(): string
    {
        return 'Cajas';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with('turnoAbierto.usuario:id,name')
            ->withCount('sesiones');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('nombre')
                ->label('Nombre')
                ->required()
                ->maxLength(60)
                ->unique(ignoreRecord: true)
                ->placeholder('Caja 2')
                ->helperText('Como la conoce la cajera. Sale en el turno y en el corte impreso.'),

            Toggle::make('activa')
                ->label('Caja activa')
                ->default(true)
                ->onColor('success')
                ->offColor('danger')
                ->helperText('Inactiva no se puede abrir. Sus cortes anteriores no cambian.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Caja')
                    ->weight('medium')
                    ->searchable(),

                TextColumn::make('estado')
                    ->label('Ahora')
                    ->state(fn (Caja $record): string => $record->turnoAbierto instanceof CajaSesion
                        ? 'Abierta por '.$record->turnoAbierto->usuario->name.' desde las '.$record->turnoAbierto->abierta_en->format('H:i')
                        : 'Cerrada')
                    ->badge()
                    ->color(fn (Caja $record): string => $record->turnoAbierto instanceof CajaSesion ? 'success' : 'gray'),

                TextColumn::make('sesiones_count')
                    ->label('Turnos')
                    ->alignCenter()
                    ->badge()
                    ->color('gray'),

                IconColumn::make('activa')
                    ->label('Activa')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('id')
            ->recordActions([
                EditAction::make(),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCajas::route('/'),
        ];
    }
}
