<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Tables;

use App\Enums\EstadoVenta;
use App\Filament\Resources\Ventas\Actions\AnularVentaAction;
use App\Filament\Resources\Ventas\Actions\CorregirPagoAction;
use App\Filament\Resources\Ventas\VentaResource;
use App\Models\PagoVenta;
use App\Models\Venta;
use App\Support\DiaDeCaja;
use App\Support\Dinero;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;

class VentasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns(self::columnas())
            // Lo último cobrado arriba: es lo que se busca cuando la clienta
            // vuelve al mostrador con el ticket en la mano.
            ->defaultSort('id', 'desc')
            ->filters([
                Filter::make('dia')
                    ->label('Fecha')
                    ->schema([
                        DatePicker::make('desde')
                            ->label('Desde')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            /*
                             * Hoy, de la misma fuente que las tarjetas de
                             * arriba (App\Support\DiaDeCaja): si cada una
                             * contara un día distinto, la tabla sale vacía
                             * mientras las tarjetas cuentan ventas.
                             */
                            ->default(fn (): string => DiaDeCaja::actual()),
                        DatePicker::make('hasta')
                            ->label('Hasta')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                    ])
                    /*
                     * $query va sin tipo a propósito: tiparlo como Builder
                     * obliga a declarar sus genéricos, y dentro de un cierre
                     * anónimo no hay dónde colgar el docblock (§9.H #13).
                     */
                    ->query(function (mixed $query, array $data): mixed {
                        if (filled($data['desde'] ?? null)) {
                            $query->whereDate('fecha_operacion', '>=', $data['desde']);
                        }

                        if (filled($data['hasta'] ?? null)) {
                            $query->whereDate('fecha_operacion', '<=', $data['hasta']);
                        }

                        return $query;
                    })
                    ->indicateUsing(function (array $data): ?string {
                        /*
                         * Carbon y no la dupla date()/strtotime(): esa última
                         * devuelve int|false y date() no acepta false. Con una
                         * fecha rara —justo lo que llega de un campo de texto—
                         * el indicador mostraría el 1 de enero de 1970 sin que
                         * nadie se entere.
                         */
                        $desde = filled($data['desde'] ?? null)
                            ? Carbon::parse((string) $data['desde'])->format('d/m/Y')
                            : null;
                        $hasta = filled($data['hasta'] ?? null)
                            ? Carbon::parse((string) $data['hasta'])->format('d/m/Y')
                            : null;

                        return match (true) {
                            $desde !== null && $hasta !== null => "Del {$desde} al {$hasta}",
                            $desde !== null                    => "Desde el {$desde}",
                            $hasta !== null                    => "Hasta el {$hasta}",
                            default                            => null,
                        };
                    }),

                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options(fn (): array => collect(EstadoVenta::cases())
                        ->mapWithKeys(fn (EstadoVenta $e): array => [$e->value => $e->etiqueta()])
                        ->all())
                    // Arranca en cobradas para que la suma de arriba signifique
                    // algo. Cambiarlo a "todos" muestra también las anuladas.
                    ->default(EstadoVenta::Cobrada->value),

                SelectFilter::make('cajero_id')
                    ->label('Cajero')
                    ->relationship('cajero', 'name')
                    ->searchable()
                    ->preload(),
            ])
            ->emptyStateHeading('No hay ventas con estos filtros')
            ->emptyStateDescription('El listado arranca en el día de hoy y solo con lo cobrado. Quitá los filtros de arriba para ver otros días o las anuladas.')
            ->recordActions(self::acciones())
            // Sin acciones masivas: no hay nada que se pueda hacer de a
            // muchas ventas que no sea peligroso.
            ->paginationPageOptions([25, 50, 100]);
    }

    /**
     * Las columnas del historial. Públicas porque las ventas de cada turno
     * (Cortes de caja → Ver) se leen igual: el mismo ticket tiene que verse
     * igual en las dos pantallas.
     *
     * @return list<TextColumn>
     */
    public static function columnas(): array
    {
        return [
            TextColumn::make('numero')
                ->label('Ticket')
                ->searchable()
                ->sortable()
                ->weight('medium')
                ->fontFamily('mono')
                // El número fiscal solo existe si la venta se emitió con
                // CAI. Va debajo porque son dos series distintas (§8.5).
                ->description(fn (Venta $record): ?string => $record->numero_fiscal),

            TextColumn::make('fecha_operacion')
                ->label('Fecha')
                ->date('d/m/Y')
                ->sortable()
                // El día real del cobro (14-oct-2026), con la hora debajo.
                ->description(fn (Venta $record): ?string => $record->cobrada_en?->format('H:i')),

            TextColumn::make('cajero.name')
                ->label('Cajero')
                ->searchable()
                ->toggleable(),

            TextColumn::make('formas_pago')
                ->label('Pago')
                ->state(fn (Venta $record): string => $record->pagos
                    ->map(fn (PagoVenta $p): string => $p->forma_pago->etiqueta())
                    ->unique()
                    ->implode(' + '))
                ->badge()
                ->color('gray'),

            TextColumn::make('total')
                ->label('Total')
                ->alignEnd()
                ->sortable()
                ->weight('bold')
                ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                /*
                     * La suma es de lo LISTADO, anuladas incluidas. Por eso el
                     * filtro de estado arranca en "cobradas": una suma que
                     * mezcla anuladas no es lo que se depositó, y ese número se
                     * lee de reojo.
                     */
                ->summarize(
                    Sum::make()
                        ->label('Suma de lo listado')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state ?? 0))
                ),

            TextColumn::make('estado')
                ->label('Estado')
                ->badge()
                ->formatStateUsing(fn (EstadoVenta $state): string => $state->etiqueta())
                ->color(fn (EstadoVenta $state): string => match ($state) {
                    EstadoVenta::Cobrada  => 'success',
                    EstadoVenta::Anulada  => 'danger',
                    EstadoVenta::Borrador => 'gray',
                })
                ->description(fn (Venta $record): ?string => $record->motivo_anulacion),
        ];
    }

    /**
     * Ver, reimprimir y anular: lo que se hace con una venta ya cobrada.
     *
     * «Ver» lleva al detalle por URL y no por modal: desde el corte de caja
     * también tiene que abrir la página de la venta, con su botón de anular.
     *
     * @return list<Action>
     */
    public static function acciones(): array
    {
        return [
            ViewAction::make()
                ->label('Ver')
                ->url(fn (Venta $record): string => VentaResource::getUrl('view', ['record' => $record])),

            Action::make('imprimir')
                ->label('Reimprimir')
                ->icon('heroicon-o-printer')
                ->color('gray')
                // Solo lo cobrado tiene papel: un borrador no tiene número.
                ->visible(fn (Venta $record): bool => $record->estado !== EstadoVenta::Borrador)
                // Marco oculto en vez de pestaña nueva: reimprimir no debe
                // sacar a nadie del listado.
                ->dispatch('imprimir-documento', fn (Venta $record): array => [
                    'url' => route('venta.ticket', $record),
                ]),

            // 15-dic-2026: "puso efectivo pero era a crédito".
            CorregirPagoAction::make(),

            AnularVentaAction::make(),
        ];
    }
}
