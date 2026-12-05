<?php

declare(strict_types=1);

use App\Enums\EstadoCajaSesion;
use Database\Seeders\TiendaSeeder;

/*
|--------------------------------------------------------------------------
| ¿SE PUEDE ACTUALIZAR AHORA? (5-dic-2026)
|--------------------------------------------------------------------------
| El actualizador de Windows lo pregunta antes de detener el sistema. Con un
| turno abierto hay una cajera que puede estar cobrando: la respuesta es no.
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->actingAs(elCajero());
});

it('sin turnos abiertos dice que sí', function (): void {
    $this->artisan('pos:puede-actualizar')
        ->assertSuccessful()
        ->expectsOutputToContain('SI');
});

it('con un turno abierto dice que no', function (): void {
    turnoAbierto();

    $this->artisan('pos:puede-actualizar')
        ->assertFailed()
        ->expectsOutputToContain('hay un turno de caja abierto');
});

it('un turno cerrado o por revisar no detiene la actualización', function (): void {
    // Los olvidados se cierran solos a las 11:59 p. m. y quedan por revisar:
    // nadie está cobrando en ellos.
    $turno = turnoAbierto();
    $turno->forceFill(['estado' => EstadoCajaSesion::PorRevisar, 'cerrada_en' => now()])->save();

    $this->artisan('pos:puede-actualizar')->assertSuccessful();
});
