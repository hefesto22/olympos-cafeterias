<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Schemas;

use App\Enums\EstadoEntrada;
use App\Models\Entrada;
use App\Models\EntradaLinea;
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
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                        ->helperText(fn (Entrada $record): ?string => self::cuadre($record)),
                    TextEntry::make('flete')
                        ->label('Flete')
                        ->placeholder('—')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                        ->helperText('Repartido en el costo de cada línea')
                        ->visible(fn (Entrada $record): bool => Dinero::comparar($record->flete, '0') > 0),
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
                        ->hiddenLabel()
                        ->columns(5)
                        ->schema([
                            TextEntry::make('descripcion')->label('Producto')->weight('medium'),
                            TextEntry::make('cantidad')
                                ->label('Cantidad')
                                ->alignEnd()
                                ->formatStateUsing(fn (mixed $state): string => Cantidad::formatear($state)),
                            // Como en la factura; las de antes del 10-dic-2026 no lo guardaban.
                            TextEntry::make('costo_factura')
                                ->label('Costo c/u')
                                ->alignEnd()
                                ->state(fn (EntradaLinea $record): string => $record->costo_factura ?? $record->costo_unitario)
                                ->formatStateUsing(fn (mixed $state): string => Dinero::formatearCosto($state)),
                            TextEntry::make('descuento')
                                ->label('Descuento')
                                ->alignEnd()
                                ->formatStateUsing(fn (mixed $state): string => Dinero::esCero($state) ? '—' : Dinero::formatear($state)),
                            TextEntry::make('importe')
                                ->label('Importe')
                                ->alignEnd()
                                ->weight('bold')
                                ->state(fn (EntradaLinea $record): string => $record->importe ?? $record->subtotal)
                                ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                                ->helperText(fn (EntradaLinea $record): ?string => self::alInventario($record)),
                        ]),
                ]),
        ]);
    }

    /**
     * Debajo del total: si cuadra con lo que dice la factura (10-dic-2026).
     */
    private static function cuadre(Entrada $entrada): ?string
    {
        if ($entrada->total_factura === null) {
            return null;
        }

        $diferencia = Dinero::redondear(Dinero::restar($entrada->total_factura, $entrada->total));

        return match (Dinero::comparar($diferencia, '0')) {
            0       => '✓ Cuadra con la factura',
            1       => 'La factura dice '.Dinero::formatear($entrada->total_factura).': faltaron '.Dinero::formatear($diferencia),
            default => 'La factura dice '.Dinero::formatear($entrada->total_factura).': se cargó '.Dinero::formatear(Dinero::restar('0', $diferencia)).' de más',
        };
    }

    /**
     * Cómo entró al kardex, si no es lo mismo que el importe: con el flete
     * sumado o sin el ISV. «Al inventario L 918.19 · flete L 35.92 · sin ISV».
     */
    private static function alInventario(EntradaLinea $linea): ?string
    {
        if ($linea->importe === null || Dinero::comparar($linea->subtotal, $linea->importe) === 0) {
            return null;
        }

        $partes = ['Al inventario '.Dinero::formatear($linea->subtotal)];

        if (Dinero::comparar($linea->flete, '0') > 0) {
            $partes[] = 'flete '.Dinero::formatear($linea->flete);
        }

        if ($linea->tasa_isv !== null && Dinero::comparar($linea->tasa_isv, '0', 4) > 0) {
            $partes[] = 'sin ISV';
        }

        return implode(' · ', $partes);
    }
}
