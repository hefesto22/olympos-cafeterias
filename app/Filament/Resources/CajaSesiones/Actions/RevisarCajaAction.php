<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\Actions;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Models\CajaSesion;
use App\Models\User;
use App\Services\Caja\CerrarCajaService;
use App\Support\Dinero;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

/**
 * Contar un turno que se cerró solo a las 11:59 p. m. (4-dic-2026).
 *
 * Mismo arqueo a ciegas que el cierre normal: primero se escribe lo contado,
 * y el esperado y la diferencia aparecen DESPUÉS. La puede hacer quien abrió
 * el turno o quien tenga el permiso de revisar cajas (la dueña).
 *
 * El `$record` se tipa `?CajaSesion` con guard (§9.A1): en la cabecera del
 * detalle llega de la página, en la tabla de la fila.
 */
final class RevisarCajaAction
{
    public static function make(): Action
    {
        return Action::make('revisar')
            ->label('Contar y cerrar')
            ->icon('heroicon-o-calculator')
            ->color('danger')
            ->visible(fn (?CajaSesion $record): bool => $record instanceof CajaSesion
                && $record->estaPorRevisar()
                && self::puede($record))
            ->modalHeading(fn (?CajaSesion $record): string => 'Contar el turno #'.($record->id ?? ''))
            ->modalDescription(function (?CajaSesion $record): string {
                if (! $record instanceof CajaSesion) {
                    return '';
                }

                // 5-dic-2026: se muestra cuánto debe haber, igual que en el cierre.
                return 'Se cerró solo porque nadie lo cerró. Abrió con '.Dinero::formatear($record->monto_apertura)
                    .': debe haber '.Dinero::formatear($record->efectivoEsperado()).' en el cajón.';
            })
            ->modalSubmitActionLabel('Guardar el conteo')
            ->schema([
                TextInput::make('contado')
                    ->label('Efectivo contado')
                    ->prefix('L')
                    ->required()
                    ->numeric()
                    ->minValue(0)
                    ->helperText('Billetes y monedas de ese turno, incluido el fondo inicial.'),
                Textarea::make('notas')
                    ->label('Notas')
                    ->rows(2)
                    ->maxLength(500)
                    ->placeholder('Opcional: algo que explique una diferencia'),
            ])
            ->action(function (?CajaSesion $record, array $data): void {
                if (! $record instanceof CajaSesion) {
                    return;
                }

                /** @var User $usuario */
                $usuario = Auth::user();

                try {
                    $revisada = app(CerrarCajaService::class)->revisar($record, $usuario, (string) $data['contado'], (string) ($data['notas'] ?? ''));
                } catch (GrupoOlympoException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                $record->refresh();
                $diferencia = (string) $revisada->diferencia;

                Notification::make()
                    ->title(Dinero::esCero($diferencia)
                        ? 'Cuadró: esperado '.Dinero::formatear($revisada->efectivoEsperado())
                        : (Dinero::esNegativo($diferencia) ? 'Falta ' : 'Sobra ').Dinero::formatear($diferencia).' · esperado '.Dinero::formatear($revisada->efectivoEsperado()))
                    ->color(Dinero::esCero($diferencia) ? 'success' : 'danger')
                    ->persistent()
                    ->send();
            });
    }

    private static function puede(CajaSesion $sesion): bool
    {
        $usuario = Auth::user();

        if (! $usuario instanceof User) {
            return false;
        }

        return $usuario->id === $sesion->usuario_id || $usuario->can(Permisos::revisarCaja());
    }
}
