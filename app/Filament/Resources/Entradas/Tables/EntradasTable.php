<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Tables;

use App\Enums\EstadoEntrada;
use App\Models\Entrada;
use App\Support\Dinero;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class EntradasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('numero')
                    ->label('Número')
                    ->searchable()
                    ->sortable()
                    ->fontFamily('mono')
                    ->weight('medium'),
                TextColumn::make('fecha_operacion')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('proveedor')
                    ->label('Proveedor')
                    ->searchable()
                    ->placeholder('—')
                    ->description(fn (Entrada $record): ?string => $record->documento_proveedor),
                TextColumn::make('total')
                    ->label('Total')
                    ->alignEnd()
                    ->weight('bold')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (EstadoEntrada $state): string => $state->etiqueta())
                    ->color(fn (EstadoEntrada $state): string => $state->color())
                    ->description(fn (Entrada $record): ?string => $record->motivo_anulacion),
                TextColumn::make('usuario.name')
                    ->label('Registró')
                    ->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                // Desde Proveedores → Compras se llega con este filtro puesto.
                SelectFilter::make('proveedor_id')
                    ->label('Proveedor')
                    ->relationship('proveedorAsociado', 'nombre')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options([
                        EstadoEntrada::Registrada->value => EstadoEntrada::Registrada->etiqueta(),
                        EstadoEntrada::Anulada->value    => EstadoEntrada::Anulada->etiqueta(),
                    ]),
            ])
            ->recordActions([
                ViewAction::make()->label('Ver'),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }
}
