<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\Tables;

use App\Enums\EstadoCajaSesion;
use App\Filament\Resources\CajaSesiones\Actions\CerrarTurnoAction;
use App\Filament\Resources\CajaSesiones\Actions\RevisarCajaAction;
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

                // 5-dic-2026: cada caja tiene su corte.
                TextColumn::make('caja.nombre')
                    ->label('Caja')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('usuario.name')
                    ->label('Abrió')
                    ->description(fn (CajaSesion $record): string => $record->abierta_en->format('H:i')),

                TextColumn::make('cerradaPor.name')
                    ->label('Cerró')
                    ->placeholder(fn (CajaSesion $record): string => $record->estaPorRevisar() ? 'Se cerró solo' : 'Turno abierto')
                    ->description(fn (CajaSesion $record): ?string => $record->cerrada_en?->format('H:i')),

                // Pendiente de revisión: los totales existen pero NO se muestran
                // hasta contar, o el conteo deja de ser a ciegas (4-dic-2026).
                TextColumn::make('total_efectivo')
                    ->label('Efectivo')
                    ->alignEnd()
                    ->formatStateUsing(fn (mixed $state, CajaSesion $record): string => $record->estaPorRevisar() ? 'Por contar' : Dinero::formatear($state)),

                TextColumn::make('total_tarjeta')
                    ->label('Tarjeta')
                    ->alignEnd()
                    ->toggleable()
                    ->formatStateUsing(fn (mixed $state, CajaSesion $record): string => $record->estaPorRevisar() ? 'Por contar' : Dinero::formatear($state)),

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
                    ->color(fn (EstadoCajaSesion $state): string => $state->color()),
            ])
            // El último turno arriba: es el que se está por revisar.
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('caja_id')
                    ->label('Caja')
                    ->relationship('caja', 'nombre'),

                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options(fn (): array => collect(EstadoCajaSesion::cases())
                        ->mapWithKeys(fn (EstadoCajaSesion $e): array => [$e->value => $e->etiqueta()])
                        ->all()),
            ])
            ->recordActions([
                ViewAction::make()->label('Ver'),

                // Los que se cerraron solos a las 11:59 p. m. (4-dic-2026).
                RevisarCajaAction::make(),

                // Abiertos: los cierra quien los abrió o el administrador (5-dic-2026).
                CerrarTurnoAction::make(),

                Action::make('imprimir')
                    ->label('Imprimir corte')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    // Un turno abierto o sin contar no tiene arqueo, y adelantar el
                    // esperado es justo lo que el cierre a ciegas evita (§8.4).
                    ->visible(fn (CajaSesion $record): bool => $record->estado === EstadoCajaSesion::Cerrada)
                    ->dispatch('imprimir-documento', fn (CajaSesion $record): array => [
                        'url' => route('caja.corte', $record),
                    ]),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }
}
