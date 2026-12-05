<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\Actions;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Models\CajaSesion;
use App\Models\User;
use App\Services\Caja\CerrarCajaService;
use App\Support\Dinero;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Auth;

/**
 * Cerrar un turno ABIERTO desde Cortes de caja (5-dic-2026).
 *
 * "Si una caja ya está abierta, solo la puede cerrar el administrador o el
 * cajero que la abrió." Es para cuando la cajera se fue sin cerrar: el
 * administrador cuenta ese cajón y cierra el turno a nombre suyo
 * (`cerrada_por`). Muestra con cuánto abrió y cuánto debe haber.
 *
 * `$record` se tipa `?CajaSesion` con guard (§9.A1).
 */
final class CerrarTurnoAction
{
    public static function make(): Action
    {
        return Action::make('cerrarTurno')
            ->label('Cerrar turno')
            ->icon('heroicon-o-lock-closed')
            ->color('warning')
            ->visible(fn (?CajaSesion $record): bool => $record instanceof CajaSesion
                && $record->estaAbierta()
                && self::usuario() instanceof User
                && CerrarCajaService::puedeCerrar($record, self::usuario()))
            ->modalHeading(fn (?CajaSesion $record): string => $record instanceof CajaSesion
                ? 'Cerrar '.$record->caja->nombre.' · turno de '.$record->usuario->name
                : 'Cerrar turno')
            ->modalDescription(function (?CajaSesion $record): string {
                if (! $record instanceof CajaSesion) {
                    return '';
                }

                $r = app(CerrarCajaService::class)->resumen($record);

                return 'Abrió con '.Dinero::formatear($r['fondo'])
                    .' + ventas en efectivo '.Dinero::formatear($r['efectivo'])
                    .(Dinero::esCero($r['abonos_efectivo']) ? '' : ' + abonos en efectivo '.Dinero::formatear($r['abonos_efectivo']))
                    .(Dinero::esCero($r['devuelto']) ? '' : ' − devoluciones '.Dinero::formatear($r['devuelto']))
                    .' = debe haber '.Dinero::formatear($r['esperado']).' en el cajón.';
            })
            ->modalSubmitActionLabel('Cerrar el turno')
            ->schema([
                Text::make('Contá el efectivo de esa caja, con el fondo incluido.'),
                TextInput::make('contado')
                    ->label('Efectivo contado')
                    ->prefix('L')
                    ->required()
                    ->numeric()
                    ->minValue(0),
                Textarea::make('notas')
                    ->label('Notas')
                    ->rows(2)
                    ->maxLength(500)
                    ->placeholder('Opcional: por qué lo cerró el administrador, o algo que explique una diferencia'),
            ])
            ->action(function (?CajaSesion $record, array $data): void {
                $usuario = self::usuario();

                if (! $record instanceof CajaSesion || ! $usuario instanceof User) {
                    return;
                }

                $notas = trim((string) ($data['notas'] ?? ''));

                try {
                    $cerrada = app(CerrarCajaService::class)->cerrar($record, $usuario, Dinero::redondear((string) $data['contado']), $notas === '' ? null : $notas);
                } catch (GrupoOlympoException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $record->refresh();
                $diferencia = (string) $cerrada->diferencia;

                Notification::make()
                    ->title(Dinero::esCero($diferencia)
                        ? 'Turno cerrado: cuadró'
                        : 'Turno cerrado: '.(Dinero::esNegativo($diferencia) ? 'faltan ' : 'sobran ').Dinero::formatear(ltrim($diferencia, '-')))
                    ->color(Dinero::esCero($diferencia) ? 'success' : 'danger')
                    ->persistent()
                    ->send();
            });
    }

    private static function usuario(): ?User
    {
        $usuario = Auth::user();

        return $usuario instanceof User ? $usuario : null;
    }
}
