<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas\Actions;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Enums\EstadoVenta;
use App\Models\User;
use App\Models\Venta;
use App\Services\Venta\CobrarVentaService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;

/**
 * Anular una venta cobrada (§8.4), en un solo lugar (14-oct-2026).
 *
 * Vivía solo en la fila del listado. Ahora también está en el detalle de la
 * venta y en las ventas de cada turno (Cortes de caja → Ver): es por donde la
 * dueña llega cuando el arqueo no cuadra. Tres lugares con la misma regla
 * tienen que ser la MISMA acción, o el día que una cambie las otras dos
 * quedan anulando sin permiso o sin motivo.
 *
 * El `$record` se tipa `?Venta` con guard (§9.A1): en la cabecera del detalle
 * llega de la página, en las tablas llega de la fila.
 */
final class AnularVentaAction
{
    public static function make(): Action
    {
        return Action::make('anular')
            ->label('Anular')
            ->icon('heroicon-o-x-circle')
            ->color('danger')
            /*
             * Anular es por donde se roba. Queda con nombre, hora y motivo
             * —eso ya lo exige el servicio— pero además hace falta el permiso:
             * la cajera cobra, la dueña anula.
             */
            ->visible(fn (?Venta $record): bool => $record instanceof Venta
                && $record->estado === EstadoVenta::Cobrada
                // Con devoluciones ya no se anula: lo que queda se devuelve (4-dic-2026).
                && ! $record->devoluciones()->exists()
                && Auth::user()?->can(Permisos::anularVenta()) === true)
            ->modalHeading(fn (?Venta $record): string => 'Anular la venta '.($record->numero ?? ''))
            ->modalDescription('La venta queda en el histórico con su número quemado: un hueco en la numeración se justifica, un número repetido no. Lo que salió del inventario vuelve a él. Esta acción no se puede deshacer.')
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
                    // El servicio lo exige igual; acá se pide antes para no
                    // rebotar con un error.
                    ->helperText('Queda guardado con tu usuario y la hora. Escribí qué pasó, no "error".'),
            ])
            ->action(function (?Venta $record, array $data): void {
                if (! $record instanceof Venta) {
                    return;
                }

                /** @var User $usuario */
                $usuario = Auth::user();

                try {
                    app(CobrarVentaService::class)->anular($record, $usuario, (string) $data['motivo']);
                } catch (GrupoOlympoException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                // El servicio anula sobre su propia copia bloqueada. Esta es
                // la que está mirando la pantalla: sin refrescarla, el detalle
                // seguiría diciendo «Cobrada» y ofreciendo anular otra vez.
                $record->refresh();

                Notification::make()
                    ->title("Venta {$record->numero} anulada")
                    ->success()
                    ->send();
            });
    }
}
