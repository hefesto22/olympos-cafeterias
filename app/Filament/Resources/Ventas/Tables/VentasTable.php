<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Tables;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Enums\EstadoVenta;
use App\Models\PagoVenta;
use App\Models\User;
use App\Models\Venta;
use App\Services\Venta\CobrarVentaService;
use App\Support\Dinero;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class VentasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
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
                    ->label('Día de caja')
                    ->date('d/m/Y')
                    ->sortable()
                    // §7.5: el día de caja, no el reloj. Una venta de la 1 am
                    // pertenece al día que abrió el turno.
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
            ])
            // Lo último cobrado arriba: es lo que se busca cuando la clienta
            // vuelve al mostrador con el ticket en la mano.
            ->defaultSort('id', 'desc')
            ->filters([
                Filter::make('dia')
                    ->label('Día de caja')
                    ->schema([
                        DatePicker::make('desde')
                            ->label('Desde')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->default(now()->toDateString()),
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
            ->recordActions([
                ViewAction::make()->label('Ver'),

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

                Action::make('anular')
                    ->label('Anular')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    /*
                     * Anular es por donde se roba. Queda con nombre, hora y
                     * motivo —eso ya lo exige el servicio— pero además hace
                     * falta el permiso: la cajera cobra, la dueña anula.
                     */
                    ->visible(fn (Venta $record): bool => $record->estado === EstadoVenta::Cobrada
                        && Auth::user()?->can(Permisos::anularVenta()) === true)
                    ->modalHeading('Anular la venta')
                    ->modalDescription('La venta queda en el histórico con su número quemado: un hueco en la numeración se justifica, un número repetido no. Esta acción no se puede deshacer.')
                    ->modalSubmitActionLabel('Anular')
                    ->modalIcon('heroicon-o-x-circle')
                    ->schema([
                        Textarea::make('motivo')
                            ->label('Motivo')
                            ->required()
                            ->minLength(5)
                            ->maxLength(500)
                            ->rows(3)
                            ->autofocus()
                            // Anular sin motivo y sin usuario es por donde se
                            // roba. El servicio lo exige igual; acá se pide
                            // antes para no rebotar con un error.
                            ->helperText('Queda guardado con tu usuario y la hora. Escribí qué pasó, no "error".'),
                    ])
                    ->action(function (Venta $record, array $data): void {
                        /** @var User $usuario */
                        $usuario = Auth::user();

                        try {
                            app(CobrarVentaService::class)->anular(
                                $record,
                                $usuario,
                                (string) $data['motivo'],
                            );
                        } catch (GrupoOlympoException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()
                            ->title("Venta {$record->numero} anulada")
                            ->success()
                            ->send();
                    }),
            ])
            // Sin acciones masivas: no hay nada que se pueda hacer de a
            // muchas ventas que no sea peligroso.
            ->paginationPageOptions([25, 50, 100]);
    }
}
