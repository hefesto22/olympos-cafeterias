<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Schemas;

use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\CorreccionPago;
use App\Models\PagoVenta;
use App\Models\Venta;
use App\Models\VentaLinea;
use App\Models\VentaLineaModificador;
use App\Support\Cantidad;
use App\Support\Dinero;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Detalle de una venta.
 *
 * Es el papel que se emitió, en pantalla: las mismas líneas, los mismos
 * precios y los mismos extras que leyó la clienta. Todo sale de los snapshots
 * congelados al cobrar (§8.4), así que abrir una venta de hace tres meses
 * muestra lo que se cobró ese día — no lo que cuesta hoy.
 */
class VentaInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('La venta')
                ->icon('heroicon-o-receipt-percent')
                ->columns(4)
                ->schema([
                    TextEntry::make('numero')
                        ->label('Ticket')
                        ->fontFamily('mono')
                        ->weight('bold')
                        ->copyable(),

                    TextEntry::make('fecha_operacion')
                        ->label('Fecha')
                        ->date('d/m/Y')
                        // El día real del cobro (14-oct-2026). El arqueo va
                        // por turno; la fecha es la del calendario.
                        ->helperText(fn (Venta $record): string => 'Turno #'.$record->caja_sesion_id),

                    TextEntry::make('cobrada_en')
                        ->label('Cobrada')
                        ->dateTime('d/m/Y H:i'),

                    TextEntry::make('cajero.name')
                        ->label('Cajero'),

                    TextEntry::make('estado')
                        ->label('Estado')
                        ->badge()
                        ->formatStateUsing(fn (EstadoVenta $state): string => $state->etiqueta())
                        ->color(fn (EstadoVenta $state): string => match ($state) {
                            EstadoVenta::Cobrada  => 'success',
                            EstadoVenta::Anulada  => 'danger',
                            EstadoVenta::Borrador => 'gray',
                        }),
                ]),

            Section::make('Anulada')
                ->icon('heroicon-o-x-circle')
                ->columns(3)
                // Solo aparece si pasó: una sección vacía que dice "no anulada"
                // es ruido en el 99 % de las ventas.
                ->visible(fn (Venta $record): bool => $record->estado === EstadoVenta::Anulada)
                ->schema([
                    TextEntry::make('anulada_en')->label('Cuándo')->dateTime('d/m/Y H:i'),
                    TextEntry::make('anuladaPor.name')->label('Quién')->placeholder('—'),
                    TextEntry::make('motivo_anulacion')->label('Motivo')->columnSpanFull(),
                ]),

            // 15-dic-2026: si se cambió cómo se cobró, quién, cuándo y de qué a qué.
            Section::make('Pago cambiado')
                ->icon('heroicon-o-arrows-right-left')
                ->visible(fn (Venta $record): bool => $record->correccionesPago()->exists())
                ->schema([
                    RepeatableEntry::make('correccionesPago')
                        ->label('')
                        ->columns(3)
                        ->schema([
                            TextEntry::make('created_at')->label('Cuándo')->dateTime('d/m/Y H:i'),
                            TextEntry::make('usuario.name')->label('Quién')->placeholder('—'),
                            TextEntry::make('antes')
                                ->label('Cambio')
                                ->state(fn (CorreccionPago $record): string => self::pagosEnTexto($record->antes).' → '.self::pagosEnTexto($record->despues)),
                            TextEntry::make('motivo')->label('Motivo')->columnSpanFull(),
                        ]),
                ]),

            Section::make('Documento fiscal')
                ->icon('heroicon-o-document-check')
                ->columns(2)
                ->description('Copiado al cobrar, no leído del CAI de hoy: una reimpresión tiene que salir con el CAI que la autorizó (§8.5).')
                ->visible(fn (Venta $record): bool => $record->esFiscal())
                ->schema([
                    TextEntry::make('numero_fiscal')
                        ->label('Número de factura')
                        ->fontFamily('mono')
                        ->weight('bold')
                        ->copyable(),
                    TextEntry::make('cai_codigo')->label('CAI')->fontFamily('mono')->copyable(),
                    TextEntry::make('cai_rango_desde')
                        ->label('Rango autorizado')
                        ->fontFamily('mono')
                        ->formatStateUsing(fn (mixed $state, Venta $record): string => $state.' a '.$record->cai_rango_hasta),
                    TextEntry::make('cai_fecha_limite')->label('Fecha límite de emisión')->date('d/m/Y'),
                ]),

            Section::make('Lo que se llevó')
                ->icon('heroicon-o-shopping-bag')
                ->schema([
                    RepeatableEntry::make('lineas')
                        ->label('')
                        ->columns(4)
                        ->schema([
                            TextEntry::make('descripcion')
                                ->label('Producto')
                                ->columnSpan(2)
                                ->weight('medium')
                                // Los extras van pegados a su línea: es como se
                                // preparó la bebida y como salió en el papel.
                                ->helperText(fn (VentaLinea $record): ?string => $record->modificadores->isEmpty()
                                    ? null
                                    : $record->modificadores
                                        ->map(fn (VentaLineaModificador $m): string => Dinero::esCero($m->precio_extra)
                                            ? $m->nombre
                                            : $m->nombre.' (+'.Dinero::formatear($m->precio_extra).')')
                                        ->implode(' · ')),

                            TextEntry::make('cantidad')
                                ->label('Cant.')
                                ->alignEnd()
                                // 1.5 lb de frijol es 1.5, no 1 (13-oct-2026).
                                ->formatStateUsing(fn (mixed $state): string => Cantidad::formatear($state)),

                            TextEntry::make('total_linea')
                                ->label('Total')
                                ->alignEnd()
                                ->weight('bold')
                                ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                        ]),
                ]),

            Grid::make(2)->schema([
                Section::make('Desglose')
                    ->icon('heroicon-o-calculator')
                    ->description('El precio de lista ya trae el ISV: la base se calcula hacia atrás (§8.3 #2).')
                    ->schema([
                        TextEntry::make('subtotal')
                            ->label('Subtotal')
                            ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                        TextEntry::make('descuento')
                            ->label('Descuento')
                            ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                            ->visible(fn (Venta $record): bool => ! Dinero::esCero($record->descuento)),
                        TextEntry::make('base_imponible')
                            ->label('Base imponible')
                            ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                        TextEntry::make('isv')
                            ->label('ISV')
                            ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                        TextEntry::make('total')
                            ->label('TOTAL')
                            ->size('lg')
                            ->weight('bold')
                            ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    ]),

                Section::make('Cómo se pagó')
                    ->icon('heroicon-o-banknotes')
                    ->schema([
                        RepeatableEntry::make('pagos')
                            ->label('')
                            ->columns(2)
                            ->schema([
                                TextEntry::make('forma_pago')
                                    ->label('Forma')
                                    ->badge()
                                    ->formatStateUsing(fn (mixed $state): string => $state instanceof FormaPago
                                        ? $state->etiqueta()
                                        : (string) $state),
                                TextEntry::make('monto')
                                    ->label('Monto')
                                    ->alignEnd()
                                    ->weight('bold')
                                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state))
                                    /*
                                     * El monto es lo que quedó en la caja
                                     * (14-oct-2026). Si hubo vuelto se dice
                                     * cuánto entregó: es lo que la clienta
                                     * recuerda cuando vuelve a reclamar.
                                     */
                                    ->helperText(fn (PagoVenta $record): ?string => Dinero::esCero($record->vuelto())
                                        ? null
                                        : 'Entregó '.Dinero::formatear($record->entregado()).' · vuelto '.Dinero::formatear($record->vuelto())),
                                TextEntry::make('referencia')
                                    ->label('Referencia')
                                    ->placeholder('—')
                                    ->columnSpanFull(),
                            ]),
                    ]),
            ]),
        ]);
    }

    /**
     * «Efectivo L 286.00 + Crédito L 100.00».
     *
     * @param array<int, array<string, mixed>> $pagos
     */
    private static function pagosEnTexto(array $pagos): string
    {
        return implode(' + ', array_map(
            static fn (array $p): string => (FormaPago::tryFrom((string) ($p['forma_pago'] ?? ''))?->etiqueta() ?? (string) ($p['forma_pago'] ?? '')).' '.Dinero::formatear($p['monto'] ?? '0'),
            $pagos,
        ));
    }
}
