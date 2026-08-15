<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\Tables;

use App\Enums\EstadoCajaSesion;
use App\Models\CajaSesion;
use App\Support\Dinero;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class CajaSesionesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fecha_operacion')
                    ->label('Día de caja')
                    ->date('d/m/Y')
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (CajaSesion $record): string => 'Turno #'.$record->id),

                TextColumn::make('usuario.name')
                    ->label('Abrió')
                    ->description(fn (CajaSesion $record): string => $record->abierta_en->format('H:i')),

                TextColumn::make('cerradaPor.name')
                    ->label('Cerró')
                    ->placeholder('Turno abierto')
                    ->description(fn (CajaSesion $record): ?string => $record->cerrada_en?->format('H:i')),

                TextColumn::make('total_efectivo')
                    ->label('Efectivo')
                    ->alignEnd()
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),

                TextColumn::make('total_tarjeta')
                    ->label('Tarjeta')
                    ->alignEnd()
                    ->toggleable()
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),

                /*
                 * La diferencia va al frente y con color. Es el único número
                 * de esta tabla que pide una acción: un faltante que se repite
                 * toda la semana no es un vuelto mal dado.
                 */
                TextColumn::make('diferencia')
                    ->label('Diferencia')
                    ->alignEnd()
                    ->weight('bold')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::esCero($state)
                        ? 'Cuadró'
                        : (Dinero::esNegativo($state) ? 'Falta ' : 'Sobra ').Dinero::formatear($state))
                    ->color(fn (mixed $state): string => Dinero::esCero($state) ? 'success' : 'danger'),

                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (EstadoCajaSesion $state): string => $state->etiqueta())
                    ->color(fn (EstadoCajaSesion $state): string => $state === EstadoCajaSesion::Abierta
                        ? 'warning'
                        : 'gray'),
            ])
            // El último turno arriba: es el que se está por revisar.
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options(fn (): array => collect(EstadoCajaSesion::cases())
                        ->mapWithKeys(fn (EstadoCajaSesion $e): array => [$e->value => $e->etiqueta()])
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make()->label('Ver'),

                Action::make('imprimir')
                    ->label('Imprimir corte')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    // Un turno abierto no tiene arqueo, y adelantar el esperado
                    // es justo lo que el cierre a ciegas evita (§8.4).
                    ->visible(fn (CajaSesion $record): bool => ! $record->estaAbierta())
                    ->dispatch('imprimir-documento', fn (CajaSesion $record): array => [
                        'url' => route('caja.corte', $record),
                    ]),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }
}
