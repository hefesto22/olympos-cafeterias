<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\Schemas;

use App\Enums\EstadoCajaSesion;
use App\Models\CajaSesion;
use App\Support\Dinero;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * Detalle del corte.
 *
 * El orden importa: primero de dónde salió el dinero, después qué se esperaba
 * y al final qué se contó. Leído de arriba a abajo, el papel se explica solo
 * sin que nadie tenga que saber cómo funciona el sistema.
 */
class CajaSesionInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('El turno')
                ->icon('heroicon-o-clock')
                ->columns(4)
                ->schema([
                    TextEntry::make('fecha_operacion')
                        ->label('Día de caja')
                        ->date('d/m/Y')
                        // §7.5: el día que abrió el turno, no el del reloj.
                        ->helperText('Día de operación, no fecha del sistema'),
                    TextEntry::make('caja.nombre')->label('Caja'),
                    TextEntry::make('usuario.name')->label('Abrió'),
                    TextEntry::make('abierta_en')->label('Apertura')->dateTime('d/m/Y H:i'),
                    TextEntry::make('estado')
                        ->label('Estado')
                        ->badge()
                        ->formatStateUsing(fn (EstadoCajaSesion $state): string => $state->etiqueta())
                        ->color(fn (EstadoCajaSesion $state): string => $state->color()),
                    TextEntry::make('cerradaPor.name')->label('Cerró')
                        ->placeholder(fn (CajaSesion $record): string => $record->estaPorRevisar() ? 'Se cerró solo' : '—'),
                    TextEntry::make('cerrada_en')->label('Cierre')->dateTime('d/m/Y H:i')->placeholder('—'),
                ]),

            Section::make('Lo que entró')
                ->icon('heroicon-o-banknotes')
                ->description('Suma de los pagos de las ventas COBRADAS del turno. Las anuladas quedan fuera: ese dinero se devolvió.')
                ->columns(5)
                ->visible(fn (CajaSesion $record): bool => $record->estado === EstadoCajaSesion::Cerrada)
                ->schema([
                    TextEntry::make('total_efectivo')
                        ->label('Efectivo')
                        ->weight('bold')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('total_tarjeta')
                        ->label('Tarjeta')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('total_sin_contacto')
                        ->label('Sin contacto')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('total_transferencia')
                        ->label('Transferencia')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('total_otro')
                        ->label('Otro')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    // 5-dic-2026: fiado y abonos.
                    TextEntry::make('total_credito')
                        ->label('Fiado (no es efectivo)')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('total_abonos_efectivo')
                        ->label('Abonos en efectivo')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('total_abonos_otros')
                        ->label('Abonos por transferencia o depósito')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                ]),

            Section::make('Arqueo de efectivo')
                ->icon('heroicon-o-calculator')
                ->description('La cajera contó ANTES de ver el esperado (§8.4). Un cierre que muestra el número primero no detecta faltantes: la persona ajusta lo que escribe a lo que ve.')
                ->columns(4)
                ->visible(fn (CajaSesion $record): bool => $record->estado === EstadoCajaSesion::Cerrada)
                ->schema([
                    TextEntry::make('monto_apertura')
                        ->label('Fondo inicial')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),

                    TextEntry::make('esperado')
                        ->label('Esperado')
                        ->weight('bold')
                        ->state(fn (CajaSesion $record): string => Dinero::formatear($record->efectivoEsperado()))
                        ->helperText(fn (CajaSesion $record): string => 'Fondo + ventas en efectivo'
                            .(Dinero::esCero($record->total_abonos_efectivo ?? '0') ? '' : ' + '.Dinero::formatear($record->total_abonos_efectivo).' de abonos')
                            .(Dinero::esCero($record->total_devuelto ?? '0') ? '' : ' − '.Dinero::formatear($record->total_devuelto).' devuelto')),

                    TextEntry::make('monto_contado')
                        ->label('Contado')
                        ->weight('bold')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),

                    /*
                     * Un sobrante se pinta igual de fuerte que un faltante: casi
                     * siempre es un cobro que no se registró, y eso importa
                     * tanto como que falte plata.
                     */
                    TextEntry::make('diferencia')
                        ->label('Diferencia')
                        ->badge()
                        ->size('lg')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::esCero($state)
                            ? 'Cuadró'
                            : (Dinero::esNegativo($state) ? 'Faltante ' : 'Sobrante ').Dinero::formatear($state))
                        ->color(fn (mixed $state): string => Dinero::esCero($state) ? 'success' : 'danger'),

                    TextEntry::make('notas_cierre')
                        ->label('Notas del cierre')
                        ->placeholder('Sin notas')
                        ->columnSpanFull(),
                ]),

            /*
             * Se cerró solo a las 11:59 p. m. (4-dic-2026). Los totales existen
             * pero no se muestran: verlos antes de contar arruina el arqueo a
             * ciegas. Se cuenta con "Contar y cerrar".
             */
            Section::make('Pendiente de revisión')
                ->icon('heroicon-o-exclamation-triangle')
                ->visible(fn (CajaSesion $record): bool => $record->estaPorRevisar())
                ->schema([
                    TextEntry::make('notas_cierre')
                        ->label('')
                        ->columnSpanFull(),
                    TextEntry::make('como_se_revisa')
                        ->label('')
                        ->state('Contá el efectivo que quedó en esa caja y usá «Contar y cerrar». El esperado y la diferencia aparecen después de escribir lo contado.')
                        ->columnSpanFull(),
                ]),

            Section::make('Turno abierto')
                ->icon('heroicon-o-lock-open')
                ->visible(fn (CajaSesion $record): bool => $record->estaAbierta())
                ->schema([
                    TextEntry::make('monto_apertura')
                        ->label('Fondo inicial')
                        ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),
                    TextEntry::make('aviso')
                        ->label('')
                        // Mostrar el esperado antes de contar rompe el arqueo a
                        // ciegas. Ni siquiera acá se adelanta.
                        ->state('El arqueo aparece cuando se cierre el turno. Hasta entonces el sistema no muestra cuánto debería haber: contar primero es lo que hace que el número signifique algo.')
                        ->columnSpanFull(),
                ]),
        ]);
    }
}
