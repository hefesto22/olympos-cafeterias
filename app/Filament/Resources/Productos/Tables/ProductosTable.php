<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Tables;

use App\Filament\Resources\Productos\Actions\DuplicarProductoAction;
use App\Models\Producto;
use App\Support\Negocio;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ProductosTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Producto')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->description(fn (Producto $record): ?string => $record->descripcion !== null
                        ? str($record->descripcion)->limit(60)->value()
                        : null),
                TextColumn::make('tipoProducto.nombre')
                    ->label('Tipo')
                    ->badge()
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('categoria.nombre')
                    ->label('Categoría')
                    ->badge()
                    ->color('primary')
                    ->sortable(),
                TextColumn::make('variantes_count')
                    ->label('Variantes')
                    ->counts('variantes')
                    ->alignCenter()
                    ->badge(),
                TextColumn::make('rango_precios')
                    ->label('Precio')
                    ->state(fn (Producto $record): string => self::rangoDePrecios($record))
                    ->description('Con ISV incluido')
                    ->alignEnd(),
                // Sin publicar no es un error: en gris, no en rojo. La X roja
                // en cada fila hacía parecer que todo el catálogo estaba mal.
                IconColumn::make('publicar_en_catalogo')
                    ->label('En el '.Negocio::actual()->texto('catalogo'))
                    ->boolean()
                    ->falseIcon('heroicon-o-minus')
                    ->falseColor('gray')
                    ->alignCenter(),
                IconColumn::make('activo')
                    ->label('Activo')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('orden_menu')
            ->filters([
                SelectFilter::make('tipo_producto_id')
                    ->label('Tipo')
                    ->relationship('tipoProducto', 'nombre')
                    ->preload(),
                SelectFilter::make('categoria_id')
                    ->label('Categoría')
                    ->relationship('categoria', 'nombre')
                    ->preload(),
                TernaryFilter::make('publicar_en_catalogo')->label('Publicado en el '.Negocio::actual()->texto('catalogo')),
                TernaryFilter::make('activo')->label('Activo'),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
                // Otro sabor igual, con su nombre y su código (6-dic-2026).
                DuplicarProductoAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->paginationPageOptions([25, 50, 100]);
    }

    /**
     * "L 45.00 – L 65.00" cuando el producto tiene varios tamaños.
     *
     * El precio vive en la variante (§8.2), así que un producto no tiene UN
     * precio: mostrar solo el menor mentiría en el listado del menú.
     */
    private static function rangoDePrecios(Producto $record): string
    {
        $precios = $record->variantes->pluck('precio_venta')
            ->filter()
            ->map(fn (mixed $p): float => (float) $p)
            ->sort()
            ->values();

        if ($precios->isEmpty()) {
            return '—';
        }

        $min = 'L '.number_format((float) $precios->first(), 2);

        if ($precios->count() === 1) {
            return $min;
        }

        return $min.' – L '.number_format((float) $precios->last(), 2);
    }
}
