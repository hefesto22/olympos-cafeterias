<?php

declare(strict_types=1);

use App\Domain\Exceptions\CajaException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoCajaSesion;
use App\Enums\FormaPago;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\CajaSesiones\Pages\ListCajaSesiones;
use App\Filament\Resources\CajaSesiones\Pages\ViewCajaSesion;
use App\Models\CajaSesion;
use App\Models\User;
use App\Services\Caja\AbrirCajaService;
use App\Services\Caja\CerrarCajaService;
use App\Services\Caja\CierreAutomaticoService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| LA CAJA SE CIERRA SOLA A LAS 11:59 P. M. (4-dic-2026)
|--------------------------------------------------------------------------
| "La caja se cierra en automático a las 11:59 pm cada noche y dice
| pendiente de revisión por si olvidaron algo". El sistema congela los
| totales pero NO cuenta: el conteo a ciegas lo hace quien la revisa.
*/

function turnoConVenta(string $precio = '55.00'): CajaSesion
{
    $turno = turnoAbierto();

    cobrador()->cobrar(
        sesion: $turno,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante($precio))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $precio)],
        idempotencyKey: Str::uuid()->toString(),
    );

    return $turno;
}

function cierreAutomatico(): CierreAutomaticoService
{
    return app(CierreAutomaticoService::class);
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
    $this->withoutVite();
});

it('a las 11:59 p. m. cierra el turno y lo deja pendiente de revisión, sin contar', function (): void {
    $this->travelTo(Carbon::today()->setTime(9, 0));
    $turno = turnoConVenta('55.00');

    $this->travelTo(Carbon::today()->setTime(23, 59));
    expect(cierreAutomatico()->cerrarLasOlvidadas())->toBe(1);

    $turno->refresh();

    expect($turno->estado)->toBe(EstadoCajaSesion::PorRevisar)
        ->and($turno->cerrada_automaticamente)->toBeTrue()
        ->and($turno->cerrada_en?->format('H:i'))->toBe('23:59')
        ->and((string) $turno->total_efectivo)->toBe('55.00')
        ->and($turno->monto_contado)->toBeNull()
        ->and($turno->diferencia)->toBeNull()
        ->and($turno->cerrada_por)->toBeNull();
});

it('antes de las 11:59 no toca el turno de hoy', function (): void {
    $this->travelTo(Carbon::today()->setTime(9, 0));
    $turno = turnoAbierto();

    $this->travelTo(Carbon::today()->setTime(23, 58));

    expect(cierreAutomatico()->cerrarLasOlvidadas())->toBe(0)
        ->and($turno->refresh()->estaAbierta())->toBeTrue();
});

it('si la PC estaba apagada, al prender cierra el de anoche con la hora de anoche', function (): void {
    $hoy = Carbon::today();
    $this->travelTo($hoy->copy()->subDay()->setTime(18, 0));
    $turno = turnoAbierto();

    // Apagaron la PC a las 9 p. m. y la prendieron a las 7 a. m.
    $this->travelTo($hoy->copy()->setTime(7, 0));
    Artisan::call('pos:cerrar-cajas');

    $turno->refresh();

    expect($turno->estado)->toBe(EstadoCajaSesion::PorRevisar)
        ->and($turno->cerrada_en?->toDateTimeString())->toBe($hoy->copy()->subDay()->setTime(23, 59)->toDateTimeString());
});

it('con el turno pendiente se puede abrir otro y ya no se le cobra al viejo', function (): void {
    $hoy = Carbon::today();
    $this->travelTo($hoy->copy()->subDay()->setTime(18, 0));
    $viejo = turnoAbierto();

    $this->travelTo($hoy->copy()->setTime(7, 0));
    cierreAutomatico()->cerrarLasOlvidadas();

    expect(fn () => cobrador()->cobrar(
        sesion: $viejo->refresh(),
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('55.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    ))->toThrow(CajaException::class);

    $nuevo = app(AbrirCajaService::class)->abrir(laTienda(), elCajero(), '500.00');

    expect($nuevo->estaAbierta())->toBeTrue();
});

it('contar el turno pendiente lo cierra con su diferencia', function (): void {
    $this->travelTo(Carbon::today()->setTime(9, 0));
    $turno = turnoConVenta('55.00');               // fondo 500 + 55 = 555 esperado

    $this->travelTo(Carbon::today()->setTime(23, 59));
    cierreAutomatico()->cerrarLasOlvidadas();

    $duena = User::factory()->create(['name' => 'Doña Rosa']);
    // 5-dic-2026: cuenta un turno ajeno quien administra las cajas.
    $duena->assignRole(rolDeSuperAdmin());
    $revisado = app(CerrarCajaService::class)->revisar($turno, $duena, '550.00', 'Faltaron 5 de un vuelto');

    expect($revisado->estado)->toBe(EstadoCajaSesion::Cerrada)
        ->and((string) $revisado->monto_contado)->toBe('550.00')
        ->and((string) $revisado->diferencia)->toBe('-5.00')
        ->and($revisado->cerrada_por)->toBe($duena->id)
        ->and($revisado->cerrada_automaticamente)->toBeTrue()
        ->and($revisado->notas_cierre)->toContain('Contada por Doña Rosa')
        ->and(fn () => app(CerrarCajaService::class)->revisar($revisado, $duena, '550.00'))->toThrow(CajaException::class);
});

it('la base no deja un pendiente con conteo (§9.C4)', function (): void {
    $turno = turnoAbierto();

    expect(fn () => DB::transaction(fn () => DB::table('caja_sesiones')->where('id', $turno->id)->update([
        'estado'        => 'por_revisar',
        'cerrada_en'    => now(),
        'monto_contado' => '100.00',
    ])))->toThrow(QueryException::class, 'caja_sesiones_revision_sin_conteo');
});

it('el programador lo corre cada minuto, también en la tienda', function (): void {
    config(['pos.servidor_local' => true]);

    $programador = new Schedule;
    Illuminate\Support\Facades\Schedule::swap($programador);
    require base_path('routes/console.php');

    $cierre = collect($programador->events())->first(fn ($e): bool => str_contains((string) $e->command, 'pos:cerrar-cajas'));

    expect($cierre)->not->toBeNull()
        ->and($cierre->expression)->toBe('* * * * *');
});

it('en Cortes de caja se ve pendiente, sin totales, y se cuenta a ciegas', function (): void {
    $this->travelTo(Carbon::today()->setTime(9, 0));
    $turno = turnoConVenta('55.00');
    $this->travelTo(Carbon::today()->setTime(23, 59));
    cierreAutomatico()->cerrarLasOlvidadas();

    Livewire::test(ListCajaSesiones::class)
        ->assertSee('Pendiente de revisión')
        ->assertSee('Por contar')
        ->assertDontSee('L 55.00');

    Livewire::test(ViewCajaSesion::class, ['record' => $turno->getRouteKey()])
        ->callAction('revisar', ['contado' => '555.00'])
        ->assertHasNoActionErrors();

    expect($turno->refresh()->estado)->toBe(EstadoCajaSesion::Cerrada)
        ->and((string) $turno->diferencia)->toBe('0.00');
});

it('la pantalla de venta avisa el turno pendiente al abrir la caja', function (): void {
    $hoy = Carbon::today();
    $this->travelTo($hoy->copy()->subDay()->setTime(18, 0));
    turnoAbierto();
    $this->travelTo($hoy->copy()->setTime(7, 0));
    cierreAutomatico()->cerrarLasOlvidadas();

    Livewire::test(PuntoDeVentaPage::class)
        ->assertSee('Abrí la caja para empezar')
        ->assertSee('Se cerró solo a las 11:59 p. m.')
        ->assertSee('pendiente de revisión');
});

it('en la copia de consulta de la nube no cierra nada', function (): void {
    $hoy = Carbon::today();
    $this->travelTo($hoy->copy()->subDay()->setTime(18, 0));
    $turno = turnoAbierto();
    $this->travelTo($hoy->copy()->setTime(7, 0));

    config(['pos.espejo' => true]);

    expect(cierreAutomatico()->cerrarLasOlvidadas())->toBe(0)
        ->and($turno->refresh()->estaAbierta())->toBeTrue();
});
