<?php

declare(strict_types=1);

namespace App\Filament\Resources\Creditos\Actions;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Enums\FormaAbono;
use App\Models\Cliente;
use App\Models\Tienda;
use App\Models\User;
use App\Services\Credito\CreditoService;
use App\Support\Dinero;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Recibir un abono a la cuenta de crédito de un cliente (5-dic-2026).
 *
 * La misma acción en el listado de créditos y en el estado de cuenta. El
 * efectivo entra a la caja del turno de quien lo recibe; transferencia y
 * depósito solo se registran (decisión de Mauricio). El recibo sale solo si
 * la tienda imprime al cobrar.
 */
final class AbonarAction
{
    public static function make(string $nombre = 'abonar'): Action
    {
        return Action::make($nombre)
            ->label('Abonar')
            ->icon('heroicon-o-banknotes')
            ->color('success')
            ->visible(fn (?Cliente $record): bool => $record instanceof Cliente
                && Dinero::comparar($record->saldo_credito, '0') > 0
                && (Auth::user()?->can(Permisos::abonarCredito()) ?? false))
            ->modalHeading(fn (?Cliente $record): string => 'Abono de '.($record->nombre ?? ''))
            ->modalDescription(fn (?Cliente $record): string => 'Debe '.Dinero::formatear($record->saldo_credito ?? '0'))
            ->modalSubmitActionLabel('Registrar abono')
            ->schema([
                // Una clave por abono: el doble clic no registra dos (§8.3 #4).
                Hidden::make('clave')->default(fn (): string => (string) Str::uuid()),

                ToggleButtons::make('forma')
                    ->label('¿Cómo paga?')
                    ->options(FormaAbono::opciones())
                    ->default(FormaAbono::Efectivo->value)
                    ->inline()
                    ->required()
                    ->live(),

                TextInput::make('monto')
                    ->label('Monto del abono')
                    ->prefix('L')
                    ->required()
                    ->numeric()
                    ->minValue(0.01)
                    ->default(fn (?Cliente $record): string => Dinero::redondear($record->saldo_credito ?? '0'))
                    ->helperText('Viene con todo lo que debe: cambialo si abona una parte.'),

                TextInput::make('referencia')
                    ->label('Número de transferencia o de boleta')
                    ->maxLength(64)
                    ->visible(fn (Get $get): bool => $get('forma') !== FormaAbono::Efectivo->value)
                    ->helperText('Opcional, pero es lo que se busca cuando hay que verificarla.'),
            ])
            ->action(function (?Cliente $record, array $data, Component $livewire): void {
                $usuario = Auth::user();

                if (! $record instanceof Cliente || ! $usuario instanceof User) {
                    return;
                }

                $tienda = Tienda::query()->activas()->firstOrFail();

                try {
                    $abono = app(CreditoService::class)->abonar(
                        cliente: $record,
                        tienda: $tienda,
                        usuario: $usuario,
                        forma: FormaAbono::from((string) $data['forma']),
                        monto: (string) $data['monto'],
                        referencia: isset($data['referencia']) ? (string) $data['referencia'] : null,
                        idempotencyKey: (string) $data['clave'],
                    );
                } catch (GrupoOlympoException $e) {
                    Notification::make()->title('No se registró el abono')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                $record->refresh();

                Notification::make()
                    ->title('Abono '.$abono->numero.': '.Dinero::formatear($abono->monto))
                    ->body(Dinero::esCero($abono->saldo_despues)
                        ? 'Quedó al día: ya no debe nada.'
                        : 'Todavía debe '.Dinero::formatear($abono->saldo_despues).'.')
                    ->success()
                    ->actions([
                        Action::make('recibo')
                            ->label('Imprimir recibo')
                            ->icon('heroicon-o-printer')
                            ->dispatch('imprimir-documento', ['url' => route('credito.abono', $abono)]),
                    ])
                    ->persistent()
                    ->send();

                if ($tienda->imprimir_al_cobrar) {
                    $livewire->dispatch('imprimir-documento', url: route('credito.abono', $abono));
                }
            });
    }
}
