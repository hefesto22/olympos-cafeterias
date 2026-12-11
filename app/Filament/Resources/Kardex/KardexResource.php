<?php

declare(strict_types=1);

namespace App\Filament\Resources\Kardex;

use App\Enums\TipoMovimiento;
use App\Filament\Resources\Kardex\Pages\ListKardex;
use App\Models\Entrada;
use App\Models\MovimientoInventario;
use App\Models\Venta;
use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\Negocio;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * El kardex: cada movimiento de inventario, de corrido (§8.4).
 *
 * Solo lectura, sin excepciones. Un movimiento no se edita ni se borra —lo
 * impide un trigger de la base— y esta pantalla ni siquiera ofrece hacerlo.
 */
class KardexResource extends Resource
{
    protected static ?string $model = MovimientoInventario::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedListBullet;

    protected static ?string $modelLabel = 'Movimiento';

    protected static ?string $pluralModelLabel = 'Kardex';

    protected static ?string $slug = 'kardex';

    protected static ?int $navigationSort = 3;

    public static function shouldRegisterNavigation(): bool
    {
        return Negocio::actual()->usa('inventario');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Inventario';
    }

    public static function getNavigationLabel(): string
    {
        return 'Kardex';
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'variante:id,producto_id,nombre_variante',
            'variante.producto:id,nombre',
            'usuario:id,name',
            'referencia',
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('fecha_operacion')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->sortable()
                    ->description(fn (MovimientoInventario $record): ?string => $record->created_at?->format('H:i')),
                TextColumn::make('variante.producto.nombre')
                    ->label('Producto')
                    ->searchable()
                    ->description(fn (MovimientoInventario $record): ?string => $record->variante->nombre_variante),
                TextColumn::make('tipo')
                    ->label('Movimiento')
                    ->badge()
                    ->formatStateUsing(fn (TipoMovimiento $state): string => $state->etiqueta())
                    ->color(fn (TipoMovimiento $state): string => $state->color())
                    ->description(fn (MovimientoInventario $record): ?string => self::documento($record) ?? $record->motivo),
                TextColumn::make('cantidad')
                    ->label('Cantidad')
                    ->alignEnd()
                    ->weight('bold')
                    ->color(fn (MovimientoInventario $record): string => Dinero::esNegativo($record->cantidad) ? 'danger' : 'success')
                    ->formatStateUsing(fn (mixed $state): string => (Dinero::esNegativo($state) ? '' : '+').Cantidad::formatear($state)),
                TextColumn::make('costo_unitario')
                    ->label(fn (): string => Negocio::actual()->costoConIsv() ? 'Costo sin ISV' : 'Costo')
                    ->alignEnd()
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatearCosto($state)),
                TextColumn::make('existencia_resultante')
                    ->label('Queda')
                    ->alignEnd()
                    ->formatStateUsing(fn (mixed $state): string => Cantidad::formatear($state)),
                TextColumn::make('valor_resultante')
                    ->label('Valor')
                    ->alignEnd()
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                IconColumn::make('sin_existencia')
                    ->label('Sin exist.')
                    ->boolean()
                    ->trueIcon('heroicon-o-exclamation-triangle')
                    ->trueColor('warning')
                    ->falseIcon('')
                    ->alignCenter(),
                TextColumn::make('usuario.name')
                    ->label('Usuario')
                    ->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('variante_id')
                    ->label('Producto')
                    ->relationship('variante', 'sku')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => trim(($record->producto->nombre ?? '').' '.($record->nombre_variante ?? '')))
                    ->searchable(),
                SelectFilter::make('tipo')
                    ->label('Movimiento')
                    ->options(collect(TipoMovimiento::cases())
                        ->mapWithKeys(fn (TipoMovimiento $t): array => [$t->value => $t->etiqueta()])
                        ->all()),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    /**
     * "Venta PRINCIPAL-000123" / "Entrada PRINCIPAL-000004": de dónde salió.
     */
    private static function documento(MovimientoInventario $movimiento): ?string
    {
        $referencia = $movimiento->referencia;

        return match (true) {
            $referencia instanceof Venta   => 'Venta '.$referencia->numero,
            $referencia instanceof Entrada => 'Entrada '.$referencia->numero,
            default                        => null,
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ListKardex::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(mixed $record): bool
    {
        return false;
    }

    public static function canDelete(mixed $record): bool
    {
        return false;
    }
}
