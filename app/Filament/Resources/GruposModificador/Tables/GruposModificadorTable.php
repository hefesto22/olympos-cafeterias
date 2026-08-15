<?php

declare(strict_types=1);

namespace App\Filament\Resources\GruposModificador\Tables;

use App\Models\GrupoModificador;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class GruposModificadorTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Grupo')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (GrupoModificador $record): string => self::reglaLegible($record)),
                TextColumn::make('modificadores_count')
                    ->label('Opciones')
                    ->counts('modificadores')
                    ->alignCenter()
                    ->badge(),
                TextColumn::make('tiposProducto.nombre')
                    ->label('Se ofrece en')
                    ->badge()
                    ->color('gray')
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->placeholder('Sin enganchar — no aparece en ninguna venta'),
                TextColumn::make('orden')
                    ->label('Orden')
                    ->alignCenter()
                    ->sortable(),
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
     * "Elegí una · obligatorio" dice más que "min 1, max 1" a quien configura
     * el menú y no escribió el código.
     */
    private static function reglaLegible(GrupoModificador $record): string
    {
        $cuantas = $record->permiteMultiple()
            ? "hasta {$record->max_selecciones} opciones"
            : 'una sola opción';

        return $record->esObligatorio()
            ? $cuantas.' · obligatorio'
            : $cuantas.' · opcional';
    }
}
