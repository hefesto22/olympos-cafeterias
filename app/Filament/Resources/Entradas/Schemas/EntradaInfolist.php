<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Schemas;

use App\Enums\EstadoEntrada;
use App\Models\Entrada;
use App\Support\Cantidad;
use App\Support\Dinero;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class EntradaInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('La entrada')
                ->icon('heroicon-o-truck')
                ->columns(4)
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('numero')->label('Número')->fontFamily('mono')->weight('bold')->copyable(),
                    TextEntry::make('fecha_operacion')->label('Fecha')->date('d/m/Y'),
                    TextEntry::make('proveedor')->label('Proveedor')->placeholder('—'),
                    TextEntry::make('documento_proveedor')->label('Factura del proveedor')->placeholder('—')->fontFamily('mono'),
                    TextEntry::make('total')
                        ->label('Total')
                        ->weight('bold')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('usuario.name')->label('Registró'),
                    TextEntry::make('estado')
                        ->label('Estado')
                        ->badge()
                        ->formatStateUsing(fn (EstadoEntrada $state): string => $state->etiqueta())
                        ->color(fn (EstadoEntrada $state): string => $state->color()),
                    TextEntry::make('notas')->label('Notas')->placeholder('—')->columnSpanFull(),
                ]),

            Section::make('Anulada')
                ->icon('heroicon-o-x-circle')
                ->columns(3)
                ->columnSpanFull()
                ->visible(fn (Entrada $record): bool => $record->estaAnulada())
                ->schema([
                    TextEntry::make('anulada_en')->label('Cuándo')->dateTime('d/m/Y H:i'),
                    TextEntry::make('anuladaPor.name')->label('Quién')->placeholder('—'),
                    TextEntry::make('motivo_anulacion')->label('Motivo')->columnSpanFull(),
                ]),

            Section::make('Lo que llegó')
                ->icon('heroicon-o-cube')
                ->columnSpanFull()
                ->schema([
                    RepeatableEntry::make('lineas')
                        ->label('')
                        ->columns(4)
                        ->schema([
                            TextEntry::make('descripcion')->label('Producto')->weight('medium'),
                            TextEntry::make('cantidad')
                                ->label('Cantidad')
                                ->alignEnd()
                                ->formatStateUsing(fn (mixed $state): string => Cantidad::formatear($state)),
                            TextEntry::make('costo_unitario')
                                ->label('Costo de cada uno')
                                ->alignEnd()
                                ->formatStateUsing(fn (mixed $state): string => Dinero::formatearCosto($state)),
                            TextEntry::make('subtotal')
                                ->label('Subtotal')
                                ->alignEnd()
                                ->weight('bold')
                                ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                        ]),
                ]),
        ]);
    }
}
