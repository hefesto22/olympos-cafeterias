<?php

declare(strict_types=1);

use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\TipoMovimiento;
use App\Filament\Resources\Lotes\Pages\ManageLotes;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\Entrada;
use App\Models\Existencia;
use App\Models\Lote;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Inventario\AnularEntradaService;
use App\Services\Inventario\LotesService;
use App\Services\Inventario\RegistrarEntradaService;
use App\Support\Dinero;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| LOTES Y VENCIMIENTOS (4-dic-2026)
|--------------------------------------------------------------------------
| El lote es cantidad + fecha; el costo sigue siendo el promedio (decisión
| de Mauricio). Al vender sale primero lo que vence antes (FEFO) y lo ya
| vencido al final, para que quede a la vista y se dé de baja.
*/

function perecedero(string $nombre = 'Leche Sula 1 L', bool $controla = true, string $precio = '35.00'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id'     => TipoProducto::where('slug', 'abarrote')->firstOrFail()->id,
        'categoria_id'         => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'            => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'               => $nombre,
        'slug'                 => Str::slug($nombre).'-'.Str::lower(Str::random(5)),
        'activo'               => true,
        'controla_vencimiento' => $controla,
    ]);

    return Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'unidad',
        'nombre_variante'     => 'Unidad',
        'precio_venta'        => $precio,
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);
}

function recibirLote(Variante $variante, string $cantidad, ?string $vence, string $costo = '25.00', ?string $lote = null): Entrada
{
    return app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: [new LineaDeEntrada($variante->id, $cantidad, $costo, $vence, $lote)],
    );
}

function venderPerecedero(CajaSesion $turno, Variante $variante, string $cantidad): Venta
{
    $total = Dinero::redondear(Dinero::multiplicar($variante->precio_venta, $cantidad));

    return cobrador()->cobrar(
        sesion: $turno,
        cajero: elCajero(),
        lineas: [new LineaDeVenta($variante->id, 'Leche', $cantidad, (string) $variante->precio_venta, '0.1500', '0')],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $total)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

/**
 * @return array<int, string> restante de cada lote, del que vence antes al que vence después
 */
function restantes(Variante $variante): array
{
    return Lote::query()
        ->where('variante_id', $variante->varianteDeExistencia()->id)
        ->orderBy('fecha_vencimiento')
        ->pluck('restante')
        ->map(fn (mixed $r): string => (string) $r)
        ->all();
}

function existenciaDelPerecedero(Variante $variante): string
{
    return (string) Existencia::query()->where('variante_id', $variante->varianteDeExistencia()->id)->value('cantidad');
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);
    // Estos números son del kardex con el costo tal como se escribe. El costo
    // con ISV (10-dic-2026) tiene su archivo: DescuentoFleteYTotalTest.
    config(['pos.negocios.abarroteria.costo_con_isv' => false]);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('la entrada de un producto que controla vencimiento abre su lote', function (): void {
    $leche = perecedero();
    $vence = Carbon::today()->addDays(20)->toDateString();

    $entrada = recibirLote($leche, '24', $vence, lote: 'L-0458');

    $lote = Lote::query()->sole();

    expect((string) $lote->cantidad_inicial)->toBe('24.000')
        ->and((string) $lote->restante)->toBe('24.000')
        ->and($lote->fecha_vencimiento->toDateString())->toBe($vence)
        ->and($lote->codigo)->toBe('L-0458')
        ->and($lote->entrada_id)->toBe($entrada->id)
        ->and($entrada->lineas()->sole()->fecha_vencimiento?->toDateString())->toBe($vence);
});

it('sin fecha de vencimiento no entra, y vencido tampoco', function (): void {
    $leche = perecedero();

    expect(fn () => recibirLote($leche, '6', null))->toThrow(InventarioException::class, 'controla vencimiento')
        ->and(fn () => recibirLote($leche, '6', Carbon::yesterday()->toDateString()))->toThrow(InventarioException::class, 'ya está vencido');
});

it('un producto que no controla vencimiento ignora la fecha y no abre lotes', function (): void {
    $arroz = perecedero('Arroz 5 lb', controla: false);

    recibirLote($arroz, '10', Carbon::today()->addYear()->toDateString());

    expect(Lote::query()->count())->toBe(0)
        ->and(existenciaDelPerecedero($arroz))->toBe('10.000');
});

it('FEFO · vende primero lo que vence antes', function (): void {
    $leche = perecedero();
    recibirLote($leche, '10', Carbon::today()->addDays(40)->toDateString());
    recibirLote($leche, '10', Carbon::today()->addDays(5)->toDateString());

    venderPerecedero(turnoAbierto(), $leche, '12');

    // El que vence en 5 días se acabó; del de 40 días quedan 8.
    expect(restantes($leche))->toBe(['0.000', '8.000'])
        ->and(existenciaDelPerecedero($leche))->toBe('8.000');
});

it('lo ya vencido se descuenta de último: queda a la vista para darlo de baja', function (): void {
    $leche = perecedero();
    recibirLote($leche, '5', Carbon::today()->addDays(2)->toDateString());
    recibirLote($leche, '5', Carbon::today()->addDays(30)->toDateString());

    $this->travelTo(Carbon::today()->addDays(3));

    venderPerecedero(turnoAbierto(), $leche, '3');

    // El vencido sigue con sus 5; la venta salió del bueno.
    expect(restantes($leche))->toBe(['5.000', '2.000']);
});

it('la venta anulada vuelve a los mismos lotes de los que salió', function (): void {
    $leche = perecedero();
    recibirLote($leche, '4', Carbon::today()->addDays(5)->toDateString());
    recibirLote($leche, '10', Carbon::today()->addDays(40)->toDateString());

    $venta = venderPerecedero(turnoAbierto(), $leche, '6');
    expect(restantes($leche))->toBe(['0.000', '8.000']);

    cobrador()->anular($venta, elCajero(), 'Se equivocó de producto');

    expect(restantes($leche))->toBe(['4.000', '10.000'])
        ->and(existenciaDelPerecedero($leche))->toBe('14.000');
});

it('el fardo descuenta de los lotes en unidades base', function (): void {
    $leche = perecedero();
    $caja = Variante::create([
        'producto_id'         => $leche->producto_id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => 'caja-12',
        'nombre_variante'     => 'Caja de 12',
        'precio_venta'        => '400.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'variante_base_id'    => $leche->id,
        'factor_base'         => '12',
        'activo'              => true,
    ]);
    recibirLote($leche, '30', Carbon::today()->addDays(10)->toDateString());

    venderPerecedero(turnoAbierto(), $caja, '2');

    expect(restantes($leche))->toBe(['6.000']);
});

it('dar de baja un lote lo saca del kardex como ajuste, al costo promedio', function (): void {
    $leche = perecedero();
    recibirLote($leche, '10', Carbon::today()->addDays(2)->toDateString(), costo: '20.00');
    recibirLote($leche, '10', Carbon::today()->addDays(30)->toDateString(), costo: '30.00');

    $this->travelTo(Carbon::today()->addDays(3));
    $vencido = Lote::query()->orderBy('fecha_vencimiento')->firstOrFail();

    $movimiento = app(LotesService::class)->darDeBaja($vencido, elCajero(), 'Vencido');

    expect($movimiento->tipo)->toBe(TipoMovimiento::Ajuste)
        ->and((string) $movimiento->cantidad)->toBe('-10.000')
        // Promedio 25.00 × 10: el lote no tiene costo propio.
        ->and((string) $movimiento->valor)->toBe('-250.00')
        ->and($movimiento->motivo)->toContain('Vencido')
        ->and(restantes($leche))->toBe(['0.000', '10.000'])
        ->and(existenciaDelPerecedero($leche))->toBe('10.000');
});

it('anular una entrada se lleva primero lo que queda de SU lote', function (): void {
    $leche = perecedero();
    recibirLote($leche, '10', Carbon::today()->addDays(5)->toDateString());
    $segunda = recibirLote($leche, '6', Carbon::today()->addDays(60)->toDateString());

    app(AnularEntradaService::class)->anular($segunda, elCajero(), 'Era de otra tienda');

    expect(restantes($leche))->toBe(['10.000', '0.000'])
        ->and(existenciaDelPerecedero($leche))->toBe('10.000');
});

it('los lotes nunca suman más que la existencia', function (): void {
    $leche = perecedero();
    recibirLote($leche, '8', Carbon::today()->addDays(5)->toDateString());
    recibirLote($leche, '8', Carbon::today()->addDays(9)->toDateString());
    $turno = turnoAbierto();

    venderPerecedero($turno, $leche, '5');
    $anulada = venderPerecedero($turno, $leche, '7');
    cobrador()->anular($anulada, elCajero(), 'Prueba');
    venderPerecedero($turno, $leche, '3');

    $suma = (string) Lote::query()->sum('restante');

    expect(Dinero::comparar($suma, existenciaDelPerecedero($leche), 3))->toBe(0)
        ->and(MovimientoInventario::query()->count())->toBeGreaterThan(4);
});

it('la pantalla de vencimientos muestra lo que vence pronto y lo vencido, no lo lejano', function (): void {
    $leche = perecedero();
    recibirLote($leche, '5', Carbon::today()->addDays(3)->toDateString());
    recibirLote($leche, '5', Carbon::today()->addDays(200)->toDateString());

    [$pronto, $lejos] = Lote::query()->orderBy('fecha_vencimiento')->get()->all();

    Livewire::test(ManageLotes::class)
        ->assertCanSeeTableRecords([$pronto])
        ->assertCanNotSeeTableRecords([$lejos])
        ->callTableAction('dar_de_baja', $pronto, ['cantidad' => '2', 'motivo' => 'Dañado'])
        ->assertHasNoTableActionErrors();

    expect((string) $pronto->refresh()->restante)->toBe('3.000');
});
