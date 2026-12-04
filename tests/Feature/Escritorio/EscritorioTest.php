<?php

declare(strict_types=1);

use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\ModoVenta;
use App\Filament\Pages\Escritorio;
use App\Filament\Widgets\AvisosWidget;
use App\Filament\Widgets\MasVendidosDeLaSemanaWidget;
use App\Filament\Widgets\VentasDelDiaWidget;
use App\Models\Cai;
use App\Models\CajaSesion;
use App\Models\CodigoBarra;
use App\Models\Producto;
use App\Models\Venta;
use Database\Seeders\CaiDemoSeeder;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| ESCRITORIO (§14 · §16)
|--------------------------------------------------------------------------
| La portada tiene un orden y el orden es el mensaje: primero lo que hay que
| ATENDER, después lo que se vendió. Al revés, la dueña entra, ve un número
| lindo y no se entera de que la caja lleva media hora sin abrir.
|
| Un aviso que no se puede accionar es ruido, y el ruido enseña a ignorar el
| tablero entero. Estos tests vigilan justamente eso.
*/

/**
 * La instancia real del Escritorio detras del componente de prueba.
 *
 * `Testable::instance()` devuelve un Component sin tipo: todo lo que se le
 * pida sale como mixed y expect() no puede resolverlo (§9.H #15). Y como
 * `Testable` es una clase generica, el parametro TAMBIEN lleva su tipo entre
 * angulos o el nivel 7 lo rechaza por missingType.generics: no alcanza con
 * declarar bien lo que devuelve. Va otra vez en este archivo porque Pest no
 * comparte funciones entre archivos de test (§9.H #10).
 *
 * @param Testable<Escritorio> $pantalla
 */
function elEscritorio(Testable $pantalla): Escritorio
{
    /** @var Escritorio $pagina */
    $pagina = $pantalla->instance();

    return $pagina;
}

/**
 * @param Testable<MasVendidosDeLaSemanaWidget> $pantalla
 */
function elWidgetDeMasVendidos(Testable $pantalla): MasVendidosDeLaSemanaWidget
{
    /** @var MasVendidosDeLaSemanaWidget $widget */
    $widget = $pantalla->instance();

    return $widget;
}

function unaVentaDeHoy(string $precio, ?CajaSesion $sesion = null, ?string $descripcion = null): void
{
    $sesion ??= turnoAbierto();
    $variante = unaVariante($precio);

    $linea = new LineaDeVenta(
        varianteId: $variante->id,
        descripcion: $descripcion ?? 'Producto',
        cantidad: '1',
        precioUnitario: $precio,
        tasaIsv: '0.1500',
        costoUnitario: '10.0000',
    );

    cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [$linea],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $precio)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');

    $this->actingAs(elCajero());
    $this->withoutVite();
});

// ── La portada ────────────────────────────────────────────────────────────

it('muestra la fecha de hoy aunque el turno venga de ayer', function (): void {
    $sesion = turnoAbierto();
    $sesion->update(['fecha_operacion' => Carbon::today()->subDay()->toDateString()]);

    Livewire::test(Escritorio::class)
        ->assertOk()
        ->assertSee('Hoy '.Carbon::today()->format('d/m/Y'));
});

it('avisa el turno que quedó abierto de un día anterior (§8.4)', function (): void {
    $sesion = turnoAbierto();
    $sesion->update(['fecha_operacion' => Carbon::today()->subDay()->toDateString()]);

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('Abierta desde el')
        ->assertSee('Cerrá el turno');
});

it('no avisa nada raro con el turno de hoy', function (): void {
    turnoAbierto();

    Livewire::test(AvisosWidget::class)
        ->assertSee('Abierta')
        ->assertDontSee('Cerrá el turno');
});

it('pone los avisos ARRIBA de las cifras', function (): void {
    /*
     * El orden no es estético: si las cifras van primero, la dueña entra, ve
     * un número lindo y no se entera de que la caja no está abierta.
     */
    $pagina = elEscritorio(Livewire::test(Escritorio::class));

    expect($pagina->getWidgets())->toBe([
        AvisosWidget::class,
        VentasDelDiaWidget::class,
        MasVendidosDeLaSemanaWidget::class,
    ]);
});

// ── Los avisos ────────────────────────────────────────────────────────────

it('avisa que la caja está cerrada, que es lo primero de la mañana', function (): void {
    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('Cerrada')
        ->assertSee('Abrí el turno para empezar a cobrar');
});

it('muestra el turno abierto con su hora', function (): void {
    turnoAbierto();

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('Abierta');
});

it('sin CAI no alarma: operar con ticket interno es el estado normal', function (): void {
    // Va en gris, no en rojo. La cafetería funciona igual hasta que el SAR
    // emita uno.
    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('Ticket interno');
});

it('avisa cuántas facturas quedan en el CAI', function (): void {
    $this->seed(CaiDemoSeeder::class);

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('500 facturas');
});

it('avisa que el CAI venció', function (): void {
    $this->seed(CaiDemoSeeder::class);

    Cai::query()->activos()->firstOrFail()
        ->update(['fecha_limite_emision' => Carbon::today()->subDay()->toDateString()]);

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('Vencido')
        ->assertSee('tramitá uno nuevo');
});

it('cuenta los productos sin foto: es el aviso más accionable', function (): void {
    unaVariante();
    unaVariante();

    // Sin foto, la tarjeta de la venta y la del menú público muestran una
    // inicial gris, y nadie lo nota hasta que alguien lo dice.
    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('2 productos')
        ->assertSee('Sin foto');
});

it('con caja de escáner avisa lo que no tiene código, no las fotos', function (): void {
    // 13-oct-2026: en la abarrotería lo que frena la fila es tener que buscar
    // por nombre. 3,000 productos sin foto no son un aviso, son ruido.
    laTienda()->update(['modo_venta' => ModoVenta::Escaner]);

    $conCodigo = unaVariante();
    CodigoBarra::create(['variante_id' => $conCodigo->id, 'codigo' => '7421000112233', 'es_principal' => true]);
    unaVariante();

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('Códigos de barras')
        ->assertSee('1 sin código')
        ->assertDontSee('Sin foto');
});

it('no molesta cuando no hay nada que atender', function (): void {
    expect(Producto::query()->activos()->count())->toBe(0);

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('Completo');
});

// ── Las cifras del día ────────────────────────────────────────────────────

it('compara contra AYER, en lempiras y no en porcentaje', function (): void {
    $sesion = turnoAbierto();

    unaVentaDeHoy('100.00', $sesion);
    Venta::query()->latest('id')->firstOrFail()
        ->update(['fecha_operacion' => Carbon::today()->subDay()->toDateString()]);

    unaVentaDeHoy('150.00', $sesion);

    /*
     * "L 50.00 más que ayer" y no "+50 %": un +180 % sobre un día muerto no
     * dice nada, y la dueña razona en plata.
     */
    Livewire::test(VentasDelDiaWidget::class)
        ->assertOk()
        ->assertSee('L 50.00 más que ayer');
});

it('dice cuando ayer no hubo ventas, en vez de un porcentaje absurdo', function (): void {
    unaVentaDeHoy('100.00');

    Livewire::test(VentasDelDiaWidget::class)
        ->assertOk()
        ->assertSee('ayer no hubo ventas');
});

// ── Lo más vendido ────────────────────────────────────────────────────────

it('lista lo que se movió en la semana', function (): void {
    unaVentaDeHoy('60.00', null, 'Cappuccino 12 oz');

    Livewire::test(MasVendidosDeLaSemanaWidget::class)
        ->assertOk()
        ->assertSee('Cappuccino 12 oz')
        ->assertSee('L 60.00');
});

it('lo dice cuando no hay ventas, en vez de una tabla vacía', function (): void {
    Livewire::test(MasVendidosDeLaSemanaWidget::class)
        ->assertOk()
        ->assertSee('Todavía no hay ventas cobradas esta semana');
});

it('muestra cinco y no quince: un tablero se mira tres segundos', function (): void {
    $sesion = turnoAbierto();

    foreach (range(1, 8) as $i) {
        unaVentaDeHoy('50.00', $sesion, "Producto {$i}");
    }

    $widget = elWidgetDeMasVendidos(Livewire::test(MasVendidosDeLaSemanaWidget::class));

    expect($widget->masVendidos())->toHaveCount(5);
});
