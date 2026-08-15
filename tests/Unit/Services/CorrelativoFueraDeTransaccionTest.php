<?php

declare(strict_types=1);

use App\Domain\Exceptions\CaiException;
use App\Domain\Exceptions\CorrelativoException;
use App\Enums\TipoCorrelativo;
use App\Models\Tienda;
use App\Services\Venta\AsignarNumeroFiscalService;
use App\Services\Venta\SiguienteCorrelativoService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| CORRELATIVO FUERA DE TRANSACCIÓN
|--------------------------------------------------------------------------
| Este test NO puede vivir en Feature: RefreshDatabase envuelve cada test en
| una transacción, así que DB::transactionLevel() siempre vale 1 y la guarda
| nunca se dispara. Acá se arranca la app SIN RefreshDatabase, que es la única
| forma de reproducir la condición real de producción.
|
| No toca la base: la guarda lanza antes de consultar nada, y
| transactionLevel() lee un contador en memoria del objeto Connection.
*/

uses(TestCase::class);

it('se niega a entregar un correlativo fuera de una transacción', function (): void {
    expect(DB::transactionLevel())->toBe(0);

    // Un lockForUpdate() fuera de transacción se libera al instante y no
    // protege nada — pero PARECE que funciona. Mejor fallar ruidosamente que
    // entregar dos tickets con el mismo número y descubrirlo con el SAR
    // encima. La tienda ni siquiera necesita existir: la guarda va primero.
    $tienda = new Tienda(['nombre' => 'Cualquiera']);

    expect(fn () => app(SiguienteCorrelativoService::class)->tomar($tienda, TipoCorrelativo::Ticket))
        ->toThrow(CorrelativoException::class);
});

it('se niega a entregar un número fiscal fuera de una transacción', function (): void {
    expect(DB::transactionLevel())->toBe(0);

    // Mismo contrato que el correlativo interno, y acá pesa más: repetir un
    // número de factura ante el SAR no se arregla con una nota interna.
    $tienda = new Tienda(['nombre' => 'Cualquiera']);

    expect(fn () => app(AsignarNumeroFiscalService::class)->tomar($tienda))
        ->toThrow(CaiException::class);
});
