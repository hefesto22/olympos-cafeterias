<?php

declare(strict_types=1);

use App\Domain\Exceptions\InventarioException;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Services\Inventario\KardexService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
| Igual que CorrelativoFueraDeTransaccionTest: en Feature, RefreshDatabase
| envuelve todo en una transacción y esta guarda nunca se dispararía. No toca
| la base: la guarda lanza antes de consultar nada.
*/

uses(TestCase::class);

it('el kardex se niega a mover existencia fuera de una transacción', function (): void {
    expect(DB::transactionLevel())->toBe(0);

    // Un FOR UPDATE fuera de transacción se suelta al instante: dos cajas
    // venderían la última unidad y el sistema diría que todo salió bien.
    expect(fn () => app(KardexService::class)->salida(new Tienda, new Variante, '1', Carbon::today(), new User, null))
        ->toThrow(InventarioException::class, 'transacción');
});
