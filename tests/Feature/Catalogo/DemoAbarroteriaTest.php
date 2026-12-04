<?php

declare(strict_types=1);

use App\Domain\ValueObjects\CodigoBarras;
use App\Models\CodigoBarra;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\Variante;
use Database\Seeders\DemoAbarroteriaSeeder;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;

/*
| El demo es lo primero que Mauricio va a abrir en el navegador: si no siembra,
| no hay nada que probar.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    elCajero();
    config(['pos.negocio' => 'abarroteria']);
});

it('siembra productos con presentaciones, códigos válidos y existencia', function (): void {
    $this->seed(DemoAbarroteriaSeeder::class);

    $fardo = Variante::query()->where('nombre_variante', 'Fardo')->firstOrFail();

    expect(Variante::query()->count())->toBe(11)
        ->and($fardo->factor_base)->toBe('12.000')
        ->and(Existencia::query()->where('variante_id', $fardo->variante_base_id)->value('cantidad'))->toBe('120.000')
        // Todos con dígito verificador calculado: escanean de verdad (§9.F8).
        ->and(CodigoBarra::query()->pluck('codigo')->every(fn (string $c): bool => CodigoBarras::esEan13Valido($c)))->toBeTrue();
});

it('correrlo dos veces no duplica el inventario', function (): void {
    $this->seed(DemoAbarroteriaSeeder::class);
    $this->seed(DemoAbarroteriaSeeder::class);

    expect(Entrada::query()->count())->toBe(1)
        ->and(Variante::query()->count())->toBe(11);
});
