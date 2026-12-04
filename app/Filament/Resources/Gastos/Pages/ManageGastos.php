<?php

declare(strict_types=1);

namespace App\Filament\Resources\Gastos\Pages;

use App\Domain\Exceptions\GrupoOlympoException;
use App\Enums\CategoriaGasto;
use App\Filament\Resources\Gastos\GastoResource;
use App\Models\Tienda;
use App\Models\User;
use App\Services\Gastos\GastoService;
use Filament\Actions\CreateAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;

class ManageGastos extends ManageRecords
{
    protected static string $resource = GastoResource::class;

    /**
     * El gasto lo escribe GastoService, no Eloquent desde el formulario (§11).
     */
    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Registrar gasto')
                ->icon('heroicon-o-plus')
                ->using(function (array $data, CreateAction $action) {
                    /** @var User $usuario */
                    $usuario = Auth::user();

                    try {
                        return app(GastoService::class)->registrar(
                            tienda: Tienda::query()->activas()->firstOrFail(),
                            usuario: $usuario,
                            fecha: Carbon::parse((string) $data['fecha_operacion']),
                            categoria: CategoriaGasto::from((string) $data['categoria']),
                            concepto: (string) $data['concepto'],
                            monto: (string) $data['monto'],
                            pagadoA: isset($data['pagado_a']) ? (string) $data['pagado_a'] : null,
                            documento: isset($data['documento']) ? (string) $data['documento'] : null,
                        );
                    } catch (GrupoOlympoException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();
                        $action->halt();
                    }
                }),
        ];
    }
}
