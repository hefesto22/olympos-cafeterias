<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Tables;

use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Filament\Resources\Productos\Actions\ActualizarPreciosAction;
use App\Filament\Resources\Productos\Actions\DuplicarProductoAction;
use App\Models\Producto;
use App\Models\Variante;
use App\Support\Cantidad;
use App\Support\CostoConIsv;
use App\Support\Dinero;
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
use Illuminate\Support\HtmlString;

class ProductosTable
{
    public static function configure(Table $table): Table
    {
        if (Negocio::actual()->usa('inventario') && Negocio::actual()->tipoPorDefecto() !== null) {
            return self::delSuper($table);
        }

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
     * EL LISTADO DEL SÚPER (14-dic-2026): "que tenga este mismo estilo por si
     * solo quiere modificar precios de manera rápida en la tabla". Una fila
     * por producto con sus presentaciones apiladas —costo, precio y
     * existencia— y «Actualizar» abre los precios. Sin la columna del tipo:
     * en el súper ya no se elige.
     */
    private static function delSuper(Table $table): Table
    {
        $veCosto = static fn (): bool => ExistenciaResource::canViewAny();

        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Producto')
                    ->searchable()
                    ->sortable()
                    ->weight('medium')
                    ->wrap()
                    ->description(fn (Producto $record): HtmlString => self::detalle($record)),
                TextColumn::make('presentaciones')
                    ->label('Pres.')
                    ->state(fn (Producto $record): HtmlString => self::apiladas($record, static fn (Variante $v): string => '<span class="font-mono text-xs font-semibold">'.e(mb_strtoupper($v->nombre_variante ?? 'Única')).'</span>'))
                    ->html(),
                TextColumn::make('costos')
                    ->label(fn (): string => Negocio::actual()->costoConIsv() ? 'Costo con ISV' : 'Costo')
                    ->state(fn (Producto $record): HtmlString => self::apiladas($record, static function (Variante $v) use ($record): string {
                        $costo = ActualizarPreciosAction::costoDe($v, $record->variantes);

                        return $costo === null ? '<span class="text-gray-400">—</span>' : e(Dinero::formatear(CostoConIsv::paraMostrar($costo, (string) $v->tasa_isv)));
                    }, derecha: true))
                    ->html()
                    ->alignEnd()
                    ->visible($veCosto),
                TextColumn::make('precios')
                    ->label('Precio de venta')
                    ->state(fn (Producto $record): HtmlString => self::apiladas($record, static fn (Variante $v): string => Dinero::comparar((string) $v->precio_venta, '0') > 0
                        ? '<span class="font-semibold text-primary-600 dark:text-primary-400">'.e(Dinero::formatear((string) $v->precio_venta)).'</span>'
                        : '<span class="text-danger-600 dark:text-danger-400">sin precio</span>', derecha: true))
                    ->html()
                    ->alignEnd(),
                TextColumn::make('existencia')
                    ->label('Existencia')
                    ->state(fn (Producto $record): HtmlString => self::existencia($record))
                    ->html()
                    ->alignEnd(),
                TextColumn::make('categoria.nombre')
                    ->label('Categoría')
                    ->badge()
                    ->color('gray')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('activo')
                    ->label('Activo')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('nombre')
            ->filters([
                SelectFilter::make('categoria_id')
                    ->label('Categoría')
                    ->relationship('categoria', 'nombre')
                    ->preload(),
                TernaryFilter::make('activo')->label('Activo'),
            ])
            ->recordActions([
                ActualizarPreciosAction::make(),
                EditAction::make(),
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
     * Las presentaciones que se venden, de la unidad a la más grande.
     *
     * @return list<Variante>
     */
    private static function vendibles(Producto $record): array
    {
        return array_values($record->variantes
            ->filter(static fn (Variante $v): bool => (bool) $v->activo && (bool) $v->se_vende)
            ->sortBy([
                static fn (Variante $a, Variante $b): int => ($a->variante_base_id !== null) <=> ($b->variante_base_id !== null),
                static fn (Variante $a, Variante $b): int => Dinero::comparar((string) $a->factor_base, (string) $b->factor_base),
            ])
            ->values()
            ->all());
    }

    /**
     * Una línea por presentación, alineadas entre columnas.
     *
     * @param callable(Variante): string $celda
     */
    private static function apiladas(Producto $record, callable $celda, bool $derecha = false): HtmlString
    {
        $lineas = array_map(static fn (Variante $v): string => '<span class="block leading-7 tabular-nums'.($derecha ? ' text-end' : '').'">'.$celda($v).'</span>', self::vendibles($record));

        return new HtmlString($lineas === [] ? '—' : implode('', $lineas));
    }

    /** «7421000198772 · BEBIDAS · 15 % util.» */
    private static function detalle(Producto $record): HtmlString
    {
        $unidad = self::vendibles($record)[0] ?? null;
        $partes = [];

        if ($unidad instanceof Variante && $unidad->codigoPrincipal !== null) {
            $partes[] = '<span class="font-mono font-semibold">'.e($unidad->codigoPrincipal->codigo).'</span>';
        }

        if ($record->categoria !== null) {
            $partes[] = e($record->categoria->nombre);
        }

        if (is_numeric($record->ganancia)) {
            $partes[] = e(rtrim(rtrim(Dinero::redondear((string) $record->ganancia), '0'), '.')).' % util.';
        }

        return new HtmlString(implode(' · ', $partes));
    }

    /** Lo que hay, en unidades: la existencia vive en la unidad. */
    private static function existencia(Producto $record): HtmlString
    {
        $total = '0';

        foreach ($record->variantes as $variante) {
            if ($variante->variante_base_id === null) {
                foreach ($variante->existencias as $existencia) {
                    $total = Dinero::sumar($total, (string) $existencia->cantidad);
                }
            }
        }

        $color = Dinero::comparar($total, '0') > 0 ? 'text-gray-950 dark:text-white' : 'text-danger-600 dark:text-danger-400';

        return new HtmlString('<span class="font-semibold tabular-nums '.$color.'">'.e(Cantidad::formatear($total)).'</span>');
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
