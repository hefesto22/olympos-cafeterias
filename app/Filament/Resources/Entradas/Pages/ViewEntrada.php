<?php

declare(strict_types=1);

namespace App\Filament\Resources\Entradas\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Filament\Resources\Entradas\EntradaResource;
use App\Models\Entrada;
use App\Models\User;
use App\Services\Inventario\AnularEntradaService;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Support\Facades\Auth;

class ViewEntrada extends ViewRecord
{
    protected static string $resource = EntradaResource::class;

    /**
     * Acción DIRECTA en la cabecera, no dentro de un ActionGroup: ahí no recibe
     * el registro y queda invisible (§9.A1).
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('anular')
                ->label('Anular entrada')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->visible(function (): bool {
                    /** @var Entrada $entrada */
                    $entrada = $this->getRecord();

                    return ! $entrada->estaAnulada() && Auth::user()?->can(Permisos::anularEntrada()) === true;
                })
                ->modalHeading('Anular la entrada')
                ->modalDescription('Sale del inventario lo que esta entrada había metido, al costo con que entró. La entrada queda en el historial con el motivo. No se puede deshacer.')
                ->modalSubmitActionLabel('Anular')
                ->schema([
                    Textarea::make('motivo')
                        ->label('Motivo')
                        ->required()
                        ->minLength(5)
                        ->maxLength(500)
                        ->rows(3)
                        ->helperText('Queda guardado con tu usuario y la hora.'),
                ])
                ->action(function (array $data): void {
                    /** @var Entrada $entrada */
                    $entrada = $this->getRecord();
                    /** @var User $usuario */
                    $usuario = Auth::user();

                    try {
                        app(AnularEntradaService::class)->anular($entrada, $usuario, (string) $data['motivo']);
                    } catch (GrupoOlympoException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title('Entrada anulada')->success()->send();

                    $this->refreshFormData(['estado']);
                    $this->redirect(EntradaResource::getUrl('view', ['record' => $entrada]));
                }),
        ];
    }
}
