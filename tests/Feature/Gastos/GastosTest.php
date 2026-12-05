<?php

declare(strict_types=1);

use App\Domain\Exceptions\GastoException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\CategoriaGasto;
use App\Enums\FormaPago;
use App\Filament\Pages\ReportesPage;
use App\Filament\Resources\Gastos\GastoResource;
use App\Filament\Resources\Gastos\Pages\ManageGastos;
use App\Models\Gasto;
use App\Services\Gastos\GastoService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| GASTOS (13-oct-2026)
|--------------------------------------------------------------------------
| "Solo registro": no tocan la caja. Lo que importa es que el reporte diga
| cuánto quedó de verdad, y que un gasto mal cargado se anule con motivo en
| vez de desaparecer.
*/

function gastar(string $monto, CategoriaGasto $categoria = CategoriaGasto::Servicios, ?Carbon $fecha = null, string $concepto = 'Recibo de luz'): Gasto
{
    return app(GastoService::class)->registrar(
        laTienda(),
        elCajero(),
        $fecha ?? Carbon::today(),
        $categoria,
        $concepto,
        $monto,
    );
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    // El módulo viene apagado en el súper (5-dic-2026); acá se prueba encendido.
    config(['pos.negocio' => 'abarroteria', 'pos.negocios.abarroteria.modulos.gastos' => true]);
});

it('en el súper los gastos vienen apagados: ni en el menú ni por la dirección (5-dic-2026)', function (): void {
    config(['pos.negocios.abarroteria.modulos.gastos' => false]);
    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());

    expect(GastoResource::shouldRegisterNavigation())->toBeFalse()
        ->and(GastoResource::canAccess())->toBeFalse();
});

it('registra el gasto con su fecha, categoría y monto', function (): void {
    $gasto = gastar('1,250.50', fecha: Carbon::yesterday());

    expect($gasto->monto)->toBe('1250.50')
        ->and($gasto->categoria)->toBe(CategoriaGasto::Servicios)
        ->and($gasto->fecha_operacion->toDateString())->toBe(Carbon::yesterday()->toDateString())
        ->and($gasto->estaAnulado())->toBeFalse();
});

it('rechaza montos en cero, conceptos vacíos y fechas futuras', function (): void {
    expect(fn () => gastar('0'))->toThrow(GastoException::class)
        ->and(fn () => gastar('abc'))->toThrow(GastoException::class)
        ->and(fn () => gastar('100', concepto: '  '))->toThrow(GastoException::class)
        ->and(fn () => gastar('100', fecha: Carbon::tomorrow()))->toThrow(GastoException::class);

    expect(Gasto::query()->count())->toBe(0);
});

it('la base rechaza un gasto en cero aunque alguien se salte el servicio (§9.D7)', function (): void {
    $gasto = gastar('100');

    expect(fn () => DB::table('gastos')->where('id', $gasto->id)->update(['monto' => 0]))
        ->toThrow(QueryException::class, 'gastos_monto_positivo');
});

it('se anula con motivo, una sola vez', function (): void {
    $gasto = gastar('100');

    expect(fn () => app(GastoService::class)->anular($gasto, elCajero(), ' '))->toThrow(GastoException::class);

    $anulado = app(GastoService::class)->anular($gasto, elCajero(), 'Se cargó dos veces');

    expect($anulado->estaAnulado())->toBeTrue()
        ->and($anulado->motivo_anulacion)->toBe('Se cargó dos veces')
        ->and(fn () => app(GastoService::class)->anular($gasto, elCajero(), 'Otra vez'))->toThrow(GastoException::class, 'ya estaba anulado');
});

it('el resumen suma por categoría, sin anulados ni gastos fuera del rango', function (): void {
    gastar('1000.00', CategoriaGasto::Alquiler);
    gastar('250.00', CategoriaGasto::Servicios);
    gastar('150.00', CategoriaGasto::Servicios, concepto: 'Agua');
    $anulado = gastar('999.00', CategoriaGasto::Otros);
    app(GastoService::class)->anular($anulado, elCajero(), 'Error de dedo');
    gastar('500.00', CategoriaGasto::Sueldos, Carbon::today()->subDays(40));

    $resumen = app(GastoService::class)->resumen(Carbon::today()->subDays(6)->toDateString(), Carbon::today()->toDateString());

    expect($resumen['total'])->toBe('1400.00')
        ->and($resumen['categorias'])->toBe([
            ['categoria' => 'Alquiler del local', 'total' => '1000.00'],
            ['categoria' => 'Luz, agua, teléfono e internet', 'total' => '400.00'],
        ]);
});

it('los gastos NO tocan la caja: el arqueo esperado no cambia', function (): void {
    $sesion = turnoAbierto();
    $esperadoAntes = $sesion->efectivoEsperado();

    gastar('300.00', CategoriaGasto::Transporte, concepto: 'Flete de la distribuidora');

    expect($sesion->refresh()->efectivoEsperado())->toBe($esperadoAntes);
});

// ── Pantallas ─────────────────────────────────────────────────────────────

it('registra y anula desde el panel', function (): void {
    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());

    Livewire::test(ManageGastos::class)
        ->callAction('create', data: [
            'fecha_operacion' => Carbon::today()->toDateString(),
            'categoria'       => CategoriaGasto::Alquiler->value,
            'concepto'        => 'Alquiler de octubre',
            'monto'           => '4500.00',
            'pagado_a'        => 'Don Ramón',
        ])
        ->assertHasNoActionErrors();

    $gasto = Gasto::query()->firstOrFail();
    expect($gasto->monto)->toBe('4500.00');

    Livewire::test(ManageGastos::class)
        ->callTableAction('anular', $gasto, ['motivo' => 'Era del mes pasado'])
        ->assertHasNoTableActionErrors();

    expect($gasto->refresh()->estaAnulado())->toBeTrue();
});

it('con la fecha que trae el formulario (hoy) se guarda: no hay que tocarla', function (): void {
    // 14-oct-2026: el selector guarda "hoy" CON la hora en que se abrió el
    // formulario, y la regla de fecha máxima lo comparaba contra las 00:00:00
    // de hoy. Resultado: la fecha que trae por defecto no se podía guardar.
    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
    $this->travelTo(Carbon::today()->setTime(15, 30));

    Livewire::test(ManageGastos::class)
        ->callAction('create', data: [
            'categoria' => CategoriaGasto::Servicios->value,
            'concepto'  => 'Recibo de agua',
            'monto'     => '350.00',
        ])
        ->assertHasNoActionErrors();

    expect(Gasto::query()->firstOrFail()->fecha_operacion->toDateString())->toBe(Carbon::today()->toDateString());
});

it('el reporte muestra lo que quedó: margen bruto menos gastos', function (): void {
    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());

    // Una venta de 115.00 con costo 15.00: base 100.00, margen 85.00.
    // (unaVariante vive en Pest.php y usa un tipo del perfil de cafetería:
    // los perfiles son componibles, se siembran los dos.)
    $this->seed(PerfilCafeteriaSeeder::class);
    $variante = unaVariante('115.00', '15.0000');
    cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '115.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    gastar('35.00', CategoriaGasto::Insumos, concepto: 'Bolsas');

    $pagina = Livewire::test(ReportesPage::class)->assertOk()->assertSee('Lo que quedó');

    /** @var ReportesPage $instancia */
    $instancia = $pagina->instance();

    expect($instancia->utilidad())->toBe('50.00');
});

it('en la cafetería no hay gastos en el menú ni en el reporte', function (): void {
    $this->seed(PerfilCafeteriaSeeder::class);
    config(['pos.negocio' => 'cafeteria']);
    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());

    expect(GastoResource::shouldRegisterNavigation())->toBeFalse();

    Livewire::test(ReportesPage::class)->assertOk()->assertDontSee('Lo que quedó');
});
