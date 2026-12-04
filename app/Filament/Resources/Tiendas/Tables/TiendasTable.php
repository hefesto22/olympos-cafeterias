<?php

declare(strict_types=1);

namespace App\Filament\Resources\Tiendas\Tables;

use App\Enums\ModoVenta;
use App\Models\Tienda;
use App\Support\Negocio;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class TiendasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Tienda')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (Tienda $record): string => $record->codigo.' · numera '.$record->codigo.'-000001'),
                TextColumn::make('rtn')
                    ->label('RTN')
                    ->placeholder('Sin RTN')
                    ->searchable(),
                TextColumn::make('ancho_ticket')
                    ->label('Papel')
                    ->formatStateUsing(fn (int $state): string => $state.' mm')
                    ->badge()
                    ->color('gray')
                    ->alignCenter(),
                IconColumn::make('cai_activo')
                    ->label('CAI')
                    ->boolean()
                    ->alignCenter()
                    ->tooltip(fn (Tienda $record): string => $record->cai_activo
                        ? 'Emite documento fiscal'
                        : 'Ticket interno · sin crédito fiscal'),
                TextColumn::make('modo_venta')
                    ->label('Caja')
                    ->formatStateUsing(fn (?ModoVenta $state): string => $state === ModoVenta::Escaner ? 'Escáner' : 'Menú')
                    ->badge()
                    ->color('gray')
                    ->alignCenter(),
                IconColumn::make('catalogo_activo')
                    ->label(Negocio::actual()->textoTitulo('catalogo').' público')
                    ->boolean()
                    ->alignCenter(),
                IconColumn::make('activa')
                    ->label('Activa')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('nombre')
            ->filters([
                TernaryFilter::make('activa')->label('Activa'),
                TernaryFilter::make('cai_activo')->label('Con CAI'),
            ])
            ->recordActions([
                EditAction::make(),
            ])
            // Sin borrado masivo a propósito: una tienda tiene ventas,
            // correlativos y cajas colgando. Se desactiva, no se borra.
            ->paginationPageOptions([25, 50, 100]);
    }
}
