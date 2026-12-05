<?php

declare(strict_types=1);

namespace App\Filament\Resources\Creditos\RelationManagers;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Enums\TipoMovimientoCredito;
use App\Models\MovimientoCredito;
use App\Models\User;
use App\Services\Credito\CreditoService;
use App\Support\Dinero;
use App\Support\Permisos;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * El estado de cuenta (5-dic-2026): cada compra fiada, cada abono y cada
 * corrección, con el saldo que quedó después de cada uno. Solo lectura:
 * lo único que se hace desde acá es reimprimir y anular un abono.
 */
class MovimientosRelationManager extends RelationManager
{
    protected static string $relationship = 'movimientosCredito';

    protected static ?string $title = 'Estado de cuenta';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedListBullet;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Auth::user()?->can(Permisos::verCredito()) ?? false;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (mixed $query): mixed => $query->with([
                'venta:id,numero',
                'abono:id,numero,anulado_en,forma_pago,caja_sesion_id',
                'usuario:id,name',
            ]))
            ->columns([
                TextColumn::make('fecha_operacion')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->description(fn (MovimientoCredito $record): string => $record->created_at->format('h:i a')),

                TextColumn::make('tipo')
                    ->label('Movimiento')
                    ->badge()
                    ->formatStateUsing(fn (TipoMovimientoCredito $state): string => $state->etiqueta())
                    ->color(fn (TipoMovimientoCredito $state): string => $state->color()),

                TextColumn::make('descripcion')
                    ->label('Detalle')
                    ->wrap(),

                TextColumn::make('cargo')
                    ->label('Cargo')
                    ->alignEnd()
                    ->state(fn (MovimientoCredito $record): string => Dinero::comparar($record->monto, '0') > 0 ? Dinero::formatear($record->monto) : '')
                    ->color('danger'),

                TextColumn::make('abono')
                    ->label('Abono')
                    ->alignEnd()
                    ->state(fn (MovimientoCredito $record): string => Dinero::comparar($record->monto, '0') < 0
                        ? Dinero::formatear(Dinero::multiplicar((string) $record->monto, '-1'))
                        : '')
                    ->color('success'),

                TextColumn::make('saldo_resultante')
                    ->label('Saldo')
                    ->alignEnd()
                    ->weight('bold')
                    ->formatStateUsing(fn (mixed $state): string => Dinero::formatear($state)),

                TextColumn::make('usuario.name')
                    ->label('Atendió')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                Action::make('ticket')
                    ->label('Ticket')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->visible(fn (?MovimientoCredito $record): bool => $record?->venta_id !== null && $record->tipo === TipoMovimientoCredito::Cargo)
                    ->dispatch('imprimir-documento', fn (MovimientoCredito $record): array => [
                        'url' => route('venta.ticket', (int) $record->venta_id),
                    ]),

                Action::make('recibo')
                    ->label('Recibo')
                    ->icon('heroicon-o-printer')
                    ->color('gray')
                    ->visible(fn (?MovimientoCredito $record): bool => $record?->abono_id !== null && $record->tipo === TipoMovimientoCredito::Abono)
                    ->dispatch('imprimir-documento', fn (MovimientoCredito $record): array => [
                        'url' => route('credito.abono', (int) $record->abono_id),
                    ]),

                Action::make('anularAbono')
                    ->label('Anular')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (?MovimientoCredito $record): bool => $record?->tipo === TipoMovimientoCredito::Abono
                        && $record->abono !== null
                        && ! $record->abono->estaAnulado()
                        && (Auth::user()?->can(Permisos::anularAbono()) ?? false))
                    ->requiresConfirmation()
                    ->modalHeading('Anular el abono')
                    ->modalDescription('Lo que debe el cliente vuelve a subir por ese monto. Un abono en efectivo solo se anula mientras su turno siga abierto.')
                    ->schema([
                        Textarea::make('motivo')
                            ->label('Motivo')
                            ->required()
                            ->rows(2)
                            ->maxLength(500),
                    ])
                    ->action(function (?MovimientoCredito $record, array $data): void {
                        $usuario = Auth::user();

                        if (! $record instanceof MovimientoCredito || $record->abono === null || ! $usuario instanceof User) {
                            return;
                        }

                        try {
                            $abono = app(CreditoService::class)->anularAbono($record->abono, $usuario, (string) $data['motivo']);
                        } catch (GrupoOlympoException $e) {
                            Notification::make()->title('No se anuló')->body($e->getMessage())->danger()->persistent()->send();

                            return;
                        }

                        Notification::make()->title('Abono '.$abono->numero.' anulado')->success()->send();
                        $this->getOwnerRecord()->refresh();
                    }),
            ])
            ->emptyStateHeading('Sin movimientos')
            ->paginationPageOptions([25, 50, 100]);
    }
}
