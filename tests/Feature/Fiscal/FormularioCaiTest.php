<?php

declare(strict_types=1);

use App\Filament\Resources\Cais\Pages\ManageCais;
use App\Models\Cai;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| EL FORMULARIO DEL CAI (5-dic-2026)
|--------------------------------------------------------------------------
| "Más estético y funcional, rápido; que se puedan facturas y notas de
| crédito". El documento se elige con un botón y su código sale solo del
| Acuerdo 481-2017 del SAR: factura 01, nota de crédito 07.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

/**
 * @param array<string, mixed> $cambios
 *
 * @return array<string, mixed>
 */
function datosDeCai(array $cambios = []): array
{
    return [
        'uso'                  => 'factura',
        'codigo'               => 'a1b2c3-d4e5f6-a1b2c3-d4e5f6-a1b2c3-01',
        'fecha_limite_emision' => Carbon::today()->addMonths(6)->toDateString(),
        'establecimiento'      => '000',
        'punto_emision'        => '001',
        'rango_desde'          => 1,
        'rango_hasta'          => 500,
        'ultimo_emitido'       => 0,
        'activo'               => true,
        ...$cambios,
    ];
}

it('registra una factura con una sola tienda sin preguntarla, y el CAI en mayúsculas', function (): void {
    Livewire::test(ManageCais::class)
        ->callAction('create', data: datosDeCai())
        ->assertHasNoActionErrors();

    $cai = Cai::query()->sole();

    expect($cai->tienda_id)->toBe(laTienda()->id)
        ->and($cai->codigo)->toBe('A1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-01')
        ->and($cai->uso)->toBe('factura')
        ->and($cai->tipo_documento)->toBe('01')
        ->and($cai->numeroFormateado(1))->toBe('000-001-01-00000001');
});

it('la nota de crédito lleva el código 07 del SAR sin escribirlo', function (): void {
    Livewire::test(ManageCais::class)
        ->mountAction('create')
        ->fillForm(datosDeCai(['codigo' => 'B1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-02']))
        ->set('mountedActions.0.data.uso', 'nota_credito')
        ->assertSet('mountedActions.0.data.tipo_documento', '07')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Cai::query()->sole()->tipo_documento)->toBe('07');
});

it('volver a factura devuelve el código 01', function (): void {
    Livewire::test(ManageCais::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.uso', 'nota_credito')
        ->set('mountedActions.0.data.uso', 'factura')
        ->assertSet('mountedActions.0.data.tipo_documento', '01');
});

it('rechaza un CAI mal copiado diciendo cómo es', function (): void {
    Livewire::test(ManageCais::class)
        ->callAction('create', data: datosDeCai(['codigo' => 'ZZZZZZ-D4E5F6-A1B2C3-D4E5F6-A1B2C3-01']))
        ->assertHasActionErrors(['codigo' => 'regex']);

    expect(Cai::query()->count())->toBe(0);
});
