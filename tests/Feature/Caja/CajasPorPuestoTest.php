<?php

declare(strict_types=1);

use App\Domain\Exceptions\CajaException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoCajaSesion;
use App\Enums\FormaPago;
use App\Enums\Rol;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Resources\CajaSesiones\Pages\ListCajaSesiones;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Models\Caja;
use App\Models\CajaSesion;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Caja\CerrarCajaService;
use App\Services\Venta\DevolverVentaService;
use App\Support\Permisos;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\RolesDeCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
|--------------------------------------------------------------------------
| VARIAS CAJAS, CADA UNA CON SU CORTE (5-dic-2026)
|--------------------------------------------------------------------------
| "Un usuario cajero puede abrir caja y él es responsable de cerrarla y
| cuadrarla." Un turno es de UNA caja y de UNA persona.
*/

function otraCajera(string $nombre = 'Ana'): User
{
    $usuario = User::factory()->create(['name' => $nombre]);
    $usuario->assignRole(rolDeSuperAdmin());

    return $usuario;
}

function laCaja2(): Caja
{
    return laTienda()->cajas()->create(['nombre' => 'Caja 2']);
}

function abrirEn(Caja $caja, User $quien, string $fondo = '500.00'): CajaSesion
{
    return app(AbrirCajaService::class)->abrir(laTienda(), $quien, $fondo, caja: $caja);
}

function cobrarEn(CajaSesion $turno, User $quien, string $precio): void
{
    cobrador()->cobrar(
        sesion: $turno,
        cajero: $quien,
        lineas: [lineaDe(unaVariante($precio))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $precio)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');
    $this->withoutVite();
});

it('toda tienda nace con su Caja 1', function (): void {
    expect(laTienda()->cajas()->pluck('nombre')->all())->toBe(['Caja 1']);
});

it('dos cajas abiertas a la vez, y cada corte cuadra solo lo suyo', function (): void {
    $caja1 = laTienda()->cajas()->firstOrFail();
    $caja2 = laCaja2();
    $ana = otraCajera('Ana');
    $luis = otraCajera('Luis');

    $turnoAna = abrirEn($caja1, $ana, '500.00');
    $turnoLuis = abrirEn($caja2, $luis, '300.00');

    cobrarEn($turnoAna, $ana, '100.00');
    cobrarEn($turnoLuis, $luis, '40.00');

    $corteAna = app(CerrarCajaService::class)->cerrar($turnoAna, $ana, '600.00');
    $corteLuis = app(CerrarCajaService::class)->cerrar($turnoLuis, $luis, '340.00');

    expect((string) $corteAna->total_efectivo)->toBe('100.00')
        ->and((string) $corteAna->diferencia)->toBe('0.00')
        ->and($corteAna->caja_id)->toBe($caja1->id)
        ->and((string) $corteLuis->total_efectivo)->toBe('40.00')
        ->and((string) $corteLuis->diferencia)->toBe('0.00')
        ->and($corteLuis->caja_id)->toBe($caja2->id);
});

it('una persona no abre dos cajas a la vez', function (): void {
    $ana = otraCajera();
    abrirEn(laTienda()->cajas()->firstOrFail(), $ana);

    expect(fn () => abrirEn(laCaja2(), $ana))->toThrow(CajaException::class, 'Ya tenés la Caja 1 abierta');
});

it('nadie abre una caja que tiene abierta otra persona', function (): void {
    $caja1 = laTienda()->cajas()->firstOrFail();
    abrirEn($caja1, otraCajera('Ana'));

    expect(fn () => abrirEn($caja1, otraCajera('Luis')))->toThrow(CajaException::class, 'está abierta por Ana');
});

it('la base no deja dos turnos abiertos en la misma caja ni de la misma persona (§9.C4)', function (): void {
    $caja1 = laTienda()->cajas()->firstOrFail();
    $ana = otraCajera('Ana');
    $turno = abrirEn($caja1, $ana);

    $fila = fn (int $caja, int $usuario): array => [
        'tienda_id'       => laTienda()->id,
        'caja_id'         => $caja,
        'usuario_id'      => $usuario,
        'fecha_operacion' => Carbon::today()->toDateString(),
        'abierta_en'      => Carbon::now(),
        'monto_apertura'  => '0.00',
        'estado'          => 'abierta',
        'created_at'      => Carbon::now(),
        'updated_at'      => Carbon::now(),
    ];

    expect(fn () => DB::transaction(fn () => DB::table('caja_sesiones')->insert($fila($caja1->id, otraCajera('Luis')->id))))
        ->toThrow(QueryException::class, 'caja_sesiones_una_abierta_por_caja')
        ->and(fn () => DB::transaction(fn () => DB::table('caja_sesiones')->insert($fila(laCaja2()->id, $ana->id))))
        ->toThrow(QueryException::class, 'caja_sesiones_una_abierta_por_usuario')
        ->and($turno->refresh()->estaAbierta())->toBeTrue();
});

it('en la pantalla, si la única caja la tiene otra persona, avisa quién y no deja abrir', function (): void {
    abrirEn(laTienda()->cajas()->firstOrFail(), otraCajera('Ana'));

    $this->actingAs(otraCajera('Luis'));

    Livewire::test(PuntoDeVentaPage::class)
        ->assertSet('sesionId', null)
        ->assertSee('La Caja 1 está abierta por Ana')
        ->assertDontSee('¿Con cuánto efectivo abrís la caja?');
});

it('con dos cajas se elige cuál abrir, y la ocupada no se puede elegir', function (): void {
    $caja1 = laTienda()->cajas()->firstOrFail();
    $caja2 = laCaja2();
    abrirEn($caja1, otraCajera('Ana'));

    $this->actingAs(elCajero());

    Livewire::test(PuntoDeVentaPage::class)
        ->assertSee('¿Qué caja vas a abrir?')
        ->assertSee('Abierta por Ana')
        ->assertSet('cajaId', $caja2->id)
        ->call('elegirCaja', $caja1->id)
        ->assertSet('cajaId', $caja2->id)
        ->set('montoApertura', '250')
        ->call('abrirCaja')
        ->assertHasNoErrors()
        ->assertSee('Caja 2 abierta');

    expect(CajaSesion::query()->where('usuario_id', elCajero()->id)->firstOrFail()->caja_id)->toBe($caja2->id);
});

it('cada quien cobra en SU turno: la pantalla no toma el de otra persona', function (): void {
    abrirEn(laTienda()->cajas()->firstOrFail(), otraCajera('Ana'));
    abrirEn(laCaja2(), elCajero());

    $this->actingAs(elCajero());

    Livewire::test(PuntoDeVentaPage::class)
        ->assertSee('Caja 2 abierta');
});

it('la cajera ve sus cortes; la dueña los de todas las cajas', function (): void {
    foreach ([...Permisos::soloLectura('CajaSesion'), Permisos::revisarCaja(), Permisos::dePagina(PuntoDeVentaPage::class)] as $clave) {
        Permission::firstOrCreate(['name' => $clave], ['guard_name' => 'web']);
    }
    $this->seed(RolesDeCafeteriaSeeder::class);

    $ana = User::factory()->create(['name' => 'Ana']);
    $ana->assignRole(Rol::Cajera->value);
    $luis = User::factory()->create(['name' => 'Luis']);
    $luis->assignRole(Rol::Cajera->value);
    $duena = User::factory()->create(['name' => 'Rosa']);
    $duena->assignRole(Rol::Duena->value);

    $deAna = abrirEn(laTienda()->cajas()->firstOrFail(), $ana);
    $deLuis = abrirEn(laCaja2(), $luis);

    $this->actingAs($ana);
    Livewire::test(ListCajaSesiones::class)
        ->assertCanSeeTableRecords([$deAna])
        ->assertCanNotSeeTableRecords([$deLuis]);

    $this->actingAs($duena);
    Livewire::test(ListCajaSesiones::class)
        ->assertCanSeeTableRecords([$deAna, $deLuis]);
});

it('la dueña devuelve sin turno propio: con una sola caja abierta, el efectivo sale de esa', function (): void {
    $turno = turnoAbierto();
    cobrarEn($turno, elCajero(), '80.00');
    $venta = $turno->ventas()->firstOrFail();

    $devolucion = app(DevolverVentaService::class)->devolver(
        $venta,
        otraCajera('Rosa'),
        [$venta->lineas()->firstOrFail()->id => ['cantidad' => '1', 'al_estante' => true]],
        'No era el que quería',
        Str::uuid()->toString(),
    );

    expect($devolucion->caja_sesion_id)->toBe($turno->id);
});

it('con varias cajas abiertas, quien no tiene turno no devuelve: no se adivina el cajón', function (): void {
    $turno = turnoAbierto();
    abrirEn(laCaja2(), otraCajera('Ana'));
    cobrarEn($turno, elCajero(), '80.00');
    $venta = $turno->ventas()->firstOrFail();

    expect(fn () => app(DevolverVentaService::class)->devolver(
        $venta,
        otraCajera('Rosa'),
        [$venta->lineas()->firstOrFail()->id => ['cantidad' => '1', 'al_estante' => true]],
        'No era el que quería',
        Str::uuid()->toString(),
    ))->toThrow(CajaException::class, 'No tenés un turno abierto');
});

// ── 5-dic-2026: cierre con lo que debe haber, quién cierra, qué ve cada quien ──

it('al cerrar muestra con cuánto abrió y cuánto debe haber: abrió con 1,000 y vendió 2,000, cierra con 3,000', function (): void {
    $turno = abrirEn(laTienda()->cajas()->firstOrFail(), elCajero(), '1000.00');
    cobrarEn($turno, elCajero(), '2000.00');

    expect(app(CerrarCajaService::class)->resumen($turno->refresh()))->toMatchArray([
        'fondo'    => '1000.00',
        'efectivo' => '2000.00',
        'esperado' => '3000.00',
    ]);

    $this->actingAs(elCajero());

    Livewire::test(PuntoDeVentaPage::class)
        ->call('abrirCierre')
        ->assertSee('Abrió con')
        ->assertSee('L 1,000.00')
        ->assertSee('Debe haber en el cajón')
        ->assertSee('L 3,000.00');
});

it('el turno lo cierra quien lo abrió o el administrador; otra cajera no', function (): void {
    foreach ([...Permisos::soloLectura('CajaSesion'), Permisos::revisarCaja()] as $clave) {
        Permission::firstOrCreate(['name' => $clave], ['guard_name' => 'web']);
    }
    $this->seed(RolesDeCafeteriaSeeder::class);

    $ana = User::factory()->create(['name' => 'Ana']);
    $ana->assignRole(Rol::Cajera->value);
    $luis = User::factory()->create(['name' => 'Luis']);
    $luis->assignRole(Rol::Cajera->value);
    $duena = User::factory()->create(['name' => 'Rosa']);
    $duena->assignRole(Rol::Duena->value);

    $turno = abrirEn(laTienda()->cajas()->firstOrFail(), $ana);

    expect(fn () => app(CerrarCajaService::class)->cerrar($turno, $luis, '500.00'))
        ->toThrow(CajaException::class, 'Este turno es de Ana');

    $cerrado = app(CerrarCajaService::class)->cerrar($turno, $duena, '500.00', 'Ana se fue sin cerrar');

    expect($cerrado->estado)->toBe(EstadoCajaSesion::Cerrada)
        ->and($cerrado->cerrada_por)->toBe($duena->id);
});

it('el administrador cierra el turno de otra persona desde Cortes de caja', function (): void {
    $turno = abrirEn(laTienda()->cajas()->firstOrFail(), otraCajera('Ana'), '500.00');

    $this->actingAs(elCajero());

    Livewire::test(ListCajaSesiones::class)
        ->callTableAction('cerrarTurno', $turno, ['contado' => '500.00'])
        ->assertHasNoTableActionErrors();

    expect($turno->refresh()->estado)->toBe(EstadoCajaSesion::Cerrada)
        ->and($turno->cerrada_por)->toBe(elCajero()->id)
        ->and((string) $turno->diferencia)->toBe('0.00');
});

it('cada cajera ve solo lo que ella vende; el administrador ve todo', function (): void {
    foreach ([...Permisos::soloLectura('Venta'), Permisos::revisarCaja()] as $clave) {
        Permission::firstOrCreate(['name' => $clave], ['guard_name' => 'web']);
    }
    $this->seed(RolesDeCafeteriaSeeder::class);

    $ana = User::factory()->create(['name' => 'Ana']);
    $ana->assignRole(Rol::Cajera->value);
    $luis = User::factory()->create(['name' => 'Luis']);
    $luis->assignRole(Rol::Cajera->value);

    cobrarEn(abrirEn(laTienda()->cajas()->firstOrFail(), $ana), $ana, '10.00');
    cobrarEn(abrirEn(laCaja2(), $luis), $luis, '20.00');

    $deAna = Venta::query()->where('cajero_id', $ana->id)->firstOrFail();
    $deLuis = Venta::query()->where('cajero_id', $luis->id)->firstOrFail();

    $this->actingAs($ana);
    Livewire::test(ListVentas::class)
        ->assertCanSeeTableRecords([$deAna])
        ->assertCanNotSeeTableRecords([$deLuis]);

    $this->actingAs(elCajero());
    Livewire::test(ListVentas::class)
        ->assertCanSeeTableRecords([$deAna, $deLuis]);
});

it('con dos cajas libres no se elige ninguna sola: hay que escoger', function (): void {
    laCaja2();
    $this->actingAs(elCajero());

    Livewire::test(PuntoDeVentaPage::class)
        ->assertSet('cajaId', null)
        ->set('montoApertura', '500')
        ->call('abrirCaja')
        ->assertHasErrors(['cajaId'])
        ->call('elegirCaja', laTienda()->cajas()->where('nombre', 'Caja 2')->firstOrFail()->id)
        ->call('abrirCaja')
        ->assertHasNoErrors()
        ->assertSee('Caja 2 abierta');
});

it('dos cajas vendiendo a la vez no repiten número de factura', function (): void {
    $ana = otraCajera('Ana');
    $luis = otraCajera('Luis');
    $turnoAna = abrirEn(laTienda()->cajas()->firstOrFail(), $ana);
    $turnoLuis = abrirEn(laCaja2(), $luis);

    foreach (range(1, 5) as $i) {
        cobrarEn($turnoAna, $ana, '10.00');
        cobrarEn($turnoLuis, $luis, '10.00');
    }

    $numeros = Venta::query()->orderBy('id')->pluck('numero');

    expect($numeros)->toHaveCount(10)
        ->and($numeros->unique())->toHaveCount(10);

    // Y si dos procesos llegaran a tomar el mismo número, la base lo rechaza.
    $repetida = Venta::query()->firstOrFail();
    expect(fn () => DB::transaction(fn () => DB::table('ventas')->where('id', '!=', $repetida->id)->limit(1)->update(['numero' => $repetida->numero])))
        ->toThrow(QueryException::class);
});
