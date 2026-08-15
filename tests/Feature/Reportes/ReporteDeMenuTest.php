<?php

declare(strict_types=1);

use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Filament\Pages\ReportesPage;
use App\Models\CajaSesion;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Reportes\ReporteDeMenuService;
use App\Support\Dinero;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| REPORTES DEL MENÚ (§8.4 · §16)
|--------------------------------------------------------------------------
| La pregunta que contestan: "¿qué se vende y qué no?". Y la trampa que
| tienen que evitar: leer del catálogo actual en vez de los snapshots. El
| margen de marzo tiene que seguir siendo el de marzo aunque el proveedor
| haya subido el café en abril — si no, el reporte no sirve para decidir.
*/

function vender(
    Variante $variante,
    string $cantidad = '1',
    ?CajaSesion $sesion = null,
    ?string $descripcion = null,
): void {
    $sesion ??= turnoAbierto();

    $linea = new LineaDeVenta(
        varianteId: $variante->id,
        descripcion: $descripcion ?? 'Producto',
        cantidad: $cantidad,
        precioUnitario: (string) $variante->precio_venta,
        tasaIsv: (string) $variante->tasa_isv,
        costoUnitario: (string) $variante->costo,
    );

    // Dinero y no bcmul directo: bcmul exige numeric-string y un cast a
    // string no lo garantiza. Ese es exactamente el motivo por el que existe
    // la clase (§9.H #5) — y vale igual dentro de un test.
    $bruto = Dinero::redondear(Dinero::multiplicar($variante->precio_venta, $cantidad));

    cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [$linea],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $bruto)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

function elReporte(): ReporteDeMenuService
{
    return app(ReporteDeMenuService::class);
}

/**
 * El componente de prueba, ya tipado.
 *
 * `Livewire::test()` es un facade y PHPStan no puede seguir qué devuelve: al
 * encadenarle `->call()` lo resuelve por el `@mixin TestResponse` de Testable
 * en vez de por el método real, y el tipo se pierde. Envolverlo acá es lo que
 * mantiene la cadena tipada de punta a punta.
 *
 * @return Testable<ReportesPage>
 */
function laPantallaDeReportes(): Testable
{
    return Livewire::test(ReportesPage::class);
}

/**
 * La instancia real de la página detrás del componente de prueba.
 *
 * `Testable::instance()` devuelve un Component sin tipo: todo lo que se le
 * pida sale como mixed y expect() no puede resolverlo (§9.H #15). Va
 * declarada otra vez acá porque Pest NO comparte funciones entre archivos de
 * test (§9.H #10).
 *
 * @param Testable<ReportesPage> $pantalla
 */
function laPaginaDeReportes(Testable $pantalla): ReportesPage
{
    /** @var ReportesPage $pagina */
    $pagina = $pantalla->instance();

    return $pagina;
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');

    $this->actingAs(elCajero());
    $this->withoutVite();
});

// ── El resumen ────────────────────────────────────────────────────────────

it('mide el margen contra la base, no contra el total (§8.3 #2)', function (): void {
    $sesion = turnoAbierto();
    // Precio 115 con ISV → base 100. Costo 40. El margen real es 60, no 75.
    $variante = unaVariante('115.00', '40.0000');

    vender($variante, sesion: $sesion);

    $hoy = Carbon::today()->toDateString();
    $resumen = elReporte()->resumen($hoy, $hoy);

    // Contar el ISV como ganancia infla el margen y hace fijar mal los precios.
    expect($resumen['total'])->toBe('115.00')
        ->and($resumen['base'])->toBe('100.00')
        ->and($resumen['costo'])->toBe('40.00')
        ->and($resumen['margen'])->toBe('60.00')
        ->and($resumen['ventas'])->toBe(1)
        ->and($resumen['ticket'])->toBe('115.00');
});

it('no cuenta las ventas anuladas', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('100.00', '30.0000');

    vender($variante, sesion: $sesion);
    vender($variante, sesion: $sesion);

    $anulada = Venta::query()->latest('id')->firstOrFail();
    cobrador()->anular($anulada, elCajero(), 'Se equivocó de bebida');

    $hoy = Carbon::today()->toDateString();

    // Un producto que se vendió y se anuló no se vendió.
    expect(elReporte()->resumen($hoy, $hoy)['ventas'])->toBe(1);
});

it('un rango sin ventas devuelve ceros y no revienta', function (): void {
    $hoy = Carbon::today()->toDateString();
    $resumen = elReporte()->resumen($hoy, $hoy);

    expect($resumen['ventas'])->toBe(0)
        ->and($resumen['total'])->toBe('0.00')
        ->and($resumen['ticket'])->toBe('0.00')
        ->and($resumen['margen'])->toBe('0.00');
});

// ── Lo más vendido ────────────────────────────────────────────────────────

it('ordena por unidades, no por monto', function (): void {
    $sesion = turnoAbierto();

    $barato = unaVariante('20.00', '5.0000');
    $caro = unaVariante('500.00', '200.0000');

    vender($barato, '10', $sesion, 'Café americano');
    vender($caro, '1', $sesion, 'Bolsa de grano 1 kg');

    $hoy = Carbon::today()->toDateString();
    $filas = elReporte()->masVendidos($hoy, $hoy);

    // Lo que se mueve no es lo que más factura, y esa es justamente la
    // información que el reporte tiene que dar.
    expect($filas[0]['descripcion'])->toBe('Café americano')
        ->and($filas[0]['unidades'])->toBe('10')
        ->and($filas[0]['total'])->toBe('200.00')
        ->and($filas[1]['descripcion'])->toBe('Bolsa de grano 1 kg');
});

it('agrupa por la descripción congelada, no por la variante', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('50.00', '10.0000');

    vender($variante, '2', $sesion, 'Latte 12 oz');
    // La dueña renombró el producto a mitad de mes.
    vender($variante, '3', $sesion, 'Latte mediano');

    $hoy = Carbon::today()->toDateString();
    $filas = elReporte()->masVendidos($hoy, $hoy);

    // Dos filas, no una: fusionarlas escondería el cambio que explica el
    // salto de ventas.
    expect($filas)->toHaveCount(2)
        ->and(collect($filas)->pluck('descripcion')->all())
        ->toBe(['Latte mediano', 'Latte 12 oz']);
});

it('el margen por producto sale del costo congelado, no del catálogo de hoy', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('115.00', '40.0000');

    vender($variante, '1', $sesion, 'Latte 12 oz');

    // El proveedor sube el café DESPUÉS de la venta.
    $variante->update(['costo' => '90.0000']);

    $hoy = Carbon::today()->toDateString();
    $filas = elReporte()->masVendidos($hoy, $hoy);

    // Si leyera del catálogo, el margen de marzo cambiaría en abril y el
    // reporte dejaría de servir para decidir nada.
    expect($filas[0]['margen'])->toBe('60.00');
});

// ── Por hora ──────────────────────────────────────────────────────────────

it('agrupa por hora LOCAL, no por UTC', function (): void {
    /*
     * Instante FIJO y no el reloj: 02:00 UTC del 15 son las 20:00 del 14 en
     * Honduras. Con seis horas de diferencia y cambio de día, un reporte que
     * lea el timestamp crudo no puede dar por casualidad el mismo número.
     *
     * Postgres guarda timestamptz en UTC. Sin convertir, una venta de las 8 de
     * la mañana aparecería a las 2 de la tarde y el reporte diría que la
     * cafetería vende de noche.
     */
    $this->travelTo(Carbon::parse('2026-08-15 02:00:00', 'UTC'));

    $sesion = turnoAbierto();
    $variante = unaVariante('50.00', '10.0000');

    vender($variante, sesion: $sesion);

    $dia = $sesion->fecha_operacion->toDateString();
    $filas = elReporte()->porHora($dia, $dia);

    expect($filas)->toHaveCount(1)
        ->and($filas[0]['hora'])->toBe(20)
        ->and($filas[0]['ventas'])->toBe(1)
        ->and($filas[0]['total'])->toBe('50.00');
});

// ── Por categoría ─────────────────────────────────────────────────────────

it('suma por categoría del producto', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('60.00', '15.0000');

    vender($variante, '2', $sesion);

    $hoy = Carbon::today()->toDateString();
    $filas = elReporte()->porCategoria($hoy, $hoy);

    expect($filas)->not->toBeEmpty()
        ->and($filas[0]['unidades'])->toBe('2')
        ->and($filas[0]['total'])->toBe('120.00');
});

// ── La pantalla ───────────────────────────────────────────────────────────

it('la pantalla arranca en los últimos siete días', function (): void {
    /*
     * assertOk() NO se encadena acá. No es un método de Testable: viene del
     * `@mixin \Illuminate\Testing\TestResponse` que esa clase declara arriba,
     * así que PHPStan lo tipa como TestResponse aunque en runtime devuelva el
     * mismo Testable. Encadenarlo pierde el tipo del componente.
     */
    $pantalla = laPantallaDeReportes();
    $pantalla->assertOk();

    /*
     * Un solo día no dice si el croissant se vende o si ese martes pasó algo
     * raro: la semana es la unidad mínima donde un patrón se distingue del
     * ruido.
     */
    $pagina = laPaginaDeReportes($pantalla);

    expect($pagina->desde)->toBe(Carbon::today()->subDays(6)->toDateString())
        ->and($pagina->hasta)->toBe(Carbon::today()->toDateString());
});

it('los atajos de rango mueven las fechas', function (): void {
    $pantalla = laPantallaDeReportes();

    $pantalla->call('verHoy')
        ->assertSet('desde', Carbon::today()->toDateString())
        ->assertSet('hasta', Carbon::today()->toDateString());

    $pantalla->call('verMes')
        ->assertSet('desde', Carbon::today()->startOfMonth()->toDateString());
});

it('la pantalla muestra lo vendido y el pico de ventas', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('115.00', '40.0000');

    vender($variante, '3', $sesion, 'Cappuccino 12 oz');

    laPantallaDeReportes()
        ->assertOk()
        ->assertSee('Cappuccino 12 oz')
        ->assertSee('L 345.00')   // 3 x 115
        ->assertSee('L 180.00');  // margen: 3 x (100 - 40)
});

it('la barra de la hora pico llega al 100 %', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('50.00', '10.0000');

    vender($variante, sesion: $sesion);

    $horas = laPaginaDeReportes(laPantallaDeReportes()->call('verHoy'))->porHora();

    // La barra es relativa a la MEJOR hora: con una sola, esa es el 100 %.
    expect($horas)->toHaveCount(1)
        ->and($horas[0]['porcentaje'])->toBe(100)
        ->and($horas[0]['etiqueta'])->toHaveLength(5);
});

it('sin ventas la pantalla lo dice en vez de mostrar una tabla vacía', function (): void {
    laPantallaDeReportes()
        ->assertOk()
        ->assertSee('No hay ventas cobradas en este rango');
});
