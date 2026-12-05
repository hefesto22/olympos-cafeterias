<?php

declare(strict_types=1);

use App\Domain\Venta\LineaDeVenta;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Models\BrandingSetting;
use App\Models\Venta;
use App\Services\Venta\ArmarTicketService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| TICKET DE VENTA (§15)
|--------------------------------------------------------------------------
| El documento crítico: sale cientos de veces al día y es lo único que la
| clienta se lleva. Si una línea se corta o falta la leyenda fiscal, el
| problema es con la clienta o con el SAR, no con el código.
|
| Los escenarios (turnoAbierto, unaVariante, elCajero, cobrador) viven en
| tests/Pest.php, que Pest carga una vez para toda la suite.
*/

function ventaDePrueba(string $nombre = 'Latte 12 oz', string $precio = '55.00'): Venta
{
    $sesion = turnoAbierto();
    $variante = unaVariante($precio);

    $linea = new LineaDeVenta(
        varianteId: $variante->id,
        descripcion: $nombre,
        cantidad: '1',
        precioUnitario: $precio,
        tasaIsv: '0.1500',
        costoUnitario: '15.0000',
    );

    return cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [$linea],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '60.00')],
        idempotencyKey: Str::uuid()->toString(),
    );
}

beforeEach(function (): void {
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);
});

it('imprime el número, el desglose y el total', function (): void {
    $this->actingAs(elCajero());

    $venta = ventaDePrueba();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee($venta->numero)
        ->assertSee('Latte 12 oz')
        ->assertSee('Base imponible')
        ->assertSee('47.83')   // base
        ->assertSee('7.17')    // isv
        ->assertSee('55.00')   // total
        ->assertSee('Vuelto');
});

it('dice lo que la clienta entregó y el vuelto, aunque el pago guarde lo que quedó', function (): void {
    $this->actingAs(elCajero());

    $venta = ventaDePrueba(precio: '54.00');   // pagada con 60.00

    expect((string) $venta->pagos()->sole()->monto)->toBe('54.00');

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSeeInOrder(['Efectivo', '60.00', 'Vuelto', '6.00']);
});

it('avisa que NO da crédito fiscal mientras el CAI esté apagado (§8.5)', function (): void {
    $this->actingAs(elCajero());

    // La cafetería arranca sin CAI: el documento es un ticket interno y tiene
    // que decirlo. Prometer crédito fiscal sin CAI es un problema con el SAR.
    $venta = ventaDePrueba();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('NO VÁLIDO PARA CRÉDITO FISCAL');
});

it('encender el CAI después NO convierte en factura un ticket ya emitido', function (): void {
    $this->actingAs(elCajero());

    $venta = ventaDePrueba();
    $venta->tienda->update(['cai_activo' => true]);

    /*
     * El documento se juzga por el número fiscal que LLEVA, no por el toggle
     * de hoy (§8.4). Un ticket interno de ayer no se vuelve factura porque la
     * tienda haya empezado a facturar esta mañana — y al revés tampoco.
     *
     * La emisión CON CAI y el papel fiscal completo se prueban en CaiTest.
     */
    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('NO VÁLIDO PARA CRÉDITO FISCAL');
});

it('usa el ancho de papel configurado en la tienda (§8.7 #9)', function (): void {
    $this->actingAs(elCajero());

    $venta = ventaDePrueba();

    $venta->tienda->update(['ancho_ticket' => 58]);
    $this->get(route('venta.ticket', $venta))->assertSee('size: 58mm auto', false);

    $venta->tienda->update(['ancho_ticket' => 80]);
    $this->get(route('venta.ticket', $venta))->assertSee('size: 80mm auto', false);
});

it('recorta los nombres largos al ancho del papel', function (): void {
    // En 58 mm caben ~32 caracteres monoespaciados. Lo que no entra se CORTA:
    // el papel térmico no perdona, y una línea partida arruina el ticket.
    $largo = 'Café con leche de almendra extra grande para llevar';

    expect(mb_strlen(ArmarTicketService::recortar($largo, 32)))->toBeLessThanOrEqual(32)
        ->and(mb_strlen(ArmarTicketService::recortar($largo, 48)))->toBeLessThanOrEqual(48)
        // Un nombre corto no se toca.
        ->and(ArmarTicketService::recortar('Latte', 32))->toBe('Latte');
});

it('reimprimir da EXACTAMENTE el mismo papel aunque cambie el catálogo', function (): void {
    $this->actingAs(elCajero());

    $venta = ventaDePrueba();
    $primera = (string) $this->get(route('venta.ticket', $venta))->getContent();

    // Sube el precio del producto DESPUÉS de la venta.
    $venta->lineas()->first()->variante->update(['precio_venta' => '99.00']);

    $segunda = (string) $this->get(route('venta.ticket', $venta))->getContent();

    // Todo sale de los snapshots congelados (§8.4), no del catálogo.
    expect($segunda)->toBe($primera);
    expect($segunda)->toContain('55.00');
    expect($segunda)->not->toContain('99.00');
});

it('no imprime ticket de un borrador', function (): void {
    $this->actingAs(elCajero());

    $venta = ventaDePrueba();
    $venta->update(['estado' => EstadoVenta::Borrador]);

    // Un borrador no tiene número ni cobro: no hay papel que imprimir.
    $this->get(route('venta.ticket', $venta))->assertNotFound();
});

it('exige estar autenticado', function (): void {
    $venta = ventaDePrueba();

    $this->get(route('venta.ticket', $venta))->assertRedirect();
});

/**
 * La fila se crea a mano y no con BrandingSetting::current()->update(): en
 * paralelo, el panel ya cacheó al arrancar la fila de la base sin sufijo, y
 * el update caía en el vacío.
 */
function conLogo(string $ruta): void
{
    BrandingSetting::query()->delete();
    BrandingSetting::create(['logo_path' => $ruta, 'primary_color' => '#f59e0b']);
}

it('imprime el logo de la tienda embebido, sin depender de una URL (5-dic-2026)', function (): void {
    Storage::fake('public');
    // PNG de 1×1: lo justo para que el disco lo reconozca como imagen.
    Storage::disk('public')->put('branding/logo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    conLogo('branding/logo.png');

    $this->actingAs(elCajero());
    $venta = ventaDePrueba();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('class="logo" src="data:image/png;base64,', false);
});

it('sin logo cargado el ticket sale igual, con el nombre', function (): void {
    Storage::fake('public');
    conLogo('branding/no-existe.webp');

    $this->actingAs(elCajero());
    $venta = ventaDePrueba();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertDontSee('class="logo"', false)
        ->assertSee($venta->tienda->nombre);
});
