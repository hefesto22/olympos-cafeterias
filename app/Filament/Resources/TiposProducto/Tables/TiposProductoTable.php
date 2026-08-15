<?php

declare(strict_types=1);

namespace App\Filament\Resources\TiposProducto\Tables;

use App\Models\Atributo;
use App\Models\TipoProducto;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class TiposProductoTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Tipo')
                    ->searchable()
                    ->sortable()
                    ->weight('medium'),
                TextColumn::make('atributos_variante')
                    ->label('Generan variante')
                    ->state(fn (TipoProducto $record): string => self::listar($record, true))
                    ->badge()
                    ->color('primary')
                    ->placeholder('Ninguno — un solo precio por producto'),
                TextColumn::make('atributos_informativos')
                    ->label('Informativos')
                    ->state(fn (TipoProducto $record): string => self::listar($record, false))
                    ->badge()
                    ->color('gray')
                    ->placeholder('—'),
                TextColumn::make('productos_count')
                    ->label('Productos')
                    ->counts('productos')
                    ->alignCenter()
                    ->badge(),
                IconColumn::make('activo')
                    ->label('Activo')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('orden')
            ->reorderable('orden')
            ->filters([
                TernaryFilter::make('activo')->label('Activo'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    /**
     * Los dos tipos de atributo van en columnas separadas a propósito: es la
     * distinción que define si el catálogo explota en variantes o no, y una
     * lista mezclada la esconde.
     */
    private static function listar(TipoProducto $record, bool $generaVariante): string
    {
        return $record->atributos
            ->filter(fn (Atributo $a): bool => $a->genera_variante === $generaVariante)
            ->pluck('nombre')
            ->implode(', ');
    }
}
