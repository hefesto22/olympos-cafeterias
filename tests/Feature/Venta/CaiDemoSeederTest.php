<?php

declare(strict_types=1);

use App\Models\Cai;
use Database\Seeders\CaiDemoSeeder;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Support\Carbon;

/*
|--------------------------------------------------------------------------
| CAI DE PRUEBA
|--------------------------------------------------------------------------
| Un seeder que inventa una autorización del SAR y enciende la facturación
| merece sus propias pruebas: lo que tiene que hacer, y sobre todo dónde
| tiene que negarse.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);
});

it('deja la tienda facturando con un CAI vigente', function (): void {
    $this->seed(CaiDemoSeeder::class);

    $cai = Cai::query()->activos()->firstOrFail();

    expect(laTienda()->refresh()->cai_activo)->toBeTrue()
        ->and($cai->puedeEmitir())->toBeTrue()
        ->and($cai->numeroFormateado($cai->proximo()))->toBe('000-001-01-00000001')
        ->and($cai->fecha_limite_emision->greaterThan(Carbon::today()))->toBeTrue();
});

it('es idempotente: correrlo dos veces no deja dos CAI activos', function (): void {
    $this->seed(CaiDemoSeeder::class);
    $this->seed(CaiDemoSeeder::class);

    // El índice único parcial lo haría fallar, pero el seeder apaga los
    // anteriores antes de insertar en vez de chocarse contra la base.
    expect(Cai::query()->activos()->count())->toBe(1);
});

it('usa un código imposible de confundir con uno real', function (): void {
    $this->seed(CaiDemoSeeder::class);

    // Entregarle a una clienta un papel con un CAI inventado es un problema
    // fiscal. Que se note a simple vista es parte del diseño.
    expect(Cai::query()->activos()->firstOrFail()->codigo)
        ->toBe('AAAAAA-BBBBBB-CCCCCC-DDDDDD-EEEEEE-FF');
});

it('se niega a correr en producción', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    /*
     * Se invoca el seeder DIRECTO y no con la ayuda de TestCase: dentro de un
     * cierre de Pest, la variable del test es un tipo mágico que PHPStan no
     * puede resolver, y expect() se queda sin saber qué recibió.
     */
    expect(fn () => (new CaiDemoSeeder)->run())->toThrow(RuntimeException::class);

    expect(Cai::query()->count())->toBe(0)
        ->and(laTienda()->refresh()->cai_activo)->toBeFalse();
});
