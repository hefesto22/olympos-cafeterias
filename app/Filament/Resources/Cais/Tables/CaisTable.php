<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cais\Tables;

use App\Filament\Resources\Cais\Schemas\CaiForm;
use App\Models\Cai;
use App\Models\Tienda;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class CaisTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                // Facturas y notas de crédito tienen cada una su CAI (5-dic-2026).
                TextColumn::make('uso')
                    ->label('Documento')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => CaiForm::USOS[$state ?? 'factura'] ?? 'Factura')
                    ->color(fn (?string $state): string => $state === 'nota_credito' ? 'warning' : 'primary')
                    ->icon(fn (?string $state): string => $state === 'nota_credito' ? 'heroicon-m-arrow-uturn-left' : 'heroicon-m-receipt-percent'),
                TextColumn::make('tienda.nombre')
                    ->label('Tienda')
                    ->sortable()
                    ->weight('medium')
                    ->toggleable(isToggledHiddenByDefault: fn (): bool => Tienda::query()->count() <= 1),
                TextColumn::make('codigo')
                    ->label('CAI')
                    ->searchable()
                    ->copyable()
                    ->copyMessage('CAI copiado')
                    ->fontFamily('mono')
                    ->size('xs'),
                TextColumn::make('rango')
                    ->label('Rango autorizado')
                    ->state(fn (Cai $record): string => $record->rangoDesdeFormateado().' → '.$record->rangoHastaFormateado())
                    ->fontFamily('mono')
                    ->size('xs')
                    ->description(fn (Cai $record): string => 'Último emitido: '.(
                        $record->ultimo_emitido === 0
                            ? 'ninguno'
                            : $record->numeroFormateado($record->ultimo_emitido)
                    )),
                /*
                 * Lo que queda va al frente y con color: un CAI se acaba de
                 * golpe, y tramitar el siguiente en el SAR lleva días.
                 */
                TextColumn::make('disponibles')
                    ->label('Estado')
                    ->state(fn (Cai $record): string => CaiForm::estado($record))
                    ->badge()
                    ->color(fn (Cai $record): string => match (true) {
                        $record->estaVencido(), $record->estaAgotado() => 'danger',
                        $record->porAgotarse()                         => 'warning',
                        default                                        => 'success',
                    }),
                IconColumn::make('activo')
                    ->label('Activo')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('activo', 'desc')
            ->filters([
                TernaryFilter::make('activo')->label('Activo'),
            ])
            ->recordActions([
                EditAction::make()->modalWidth('3xl'),
            ])
            // Sin borrado: las facturas emitidas apuntan al CAI que las
            // autorizó, y ese vínculo tiene que sobrevivir a la auditoría.
            ->paginationPageOptions([25, 50, 100]);
    }
}
