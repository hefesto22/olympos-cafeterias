<?php

declare(strict_types=1);

use App\Domain\Exceptions\CaiException;
use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Models\Cai;
use App\Models\Cliente;
use App\Models\Venta;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| CAI — FACTURACIÓN AUTORIZADA POR EL SAR (§8.5)
|--------------------------------------------------------------------------
| El SAR no autoriza "facturar": autoriza un RANGO de números y una FECHA
| LÍMITE. Estos tests prueban que el sistema se niegue ANTES de imprimir
| cuando cualquiera de los dos se acabó — porque un documento fuera de rango
| ya está en manos de la clienta cuando alguien lo nota.
|
| Y prueban lo otro, que es igual de importante: que una reimpresión de dentro
| de seis meses salga con el CAI que la autorizó y no con el que esté vigente
| ese día.
*/

/**
 * @param array<string, mixed> $atributos
 */
function unCai(array $atributos = []): Cai
{
    return Cai::create([
        'tienda_id'            => laTienda()->id,
        'codigo'               => 'A1B2C3-D4E5F6-A1B2C3-D4E5F6-A1B2C3-01',
        'establecimiento'      => '000',
        'punto_emision'        => '001',
        'tipo_documento'       => '01',
        'rango_desde'          => 1,
        'rango_hasta'          => 100,
        'ultimo_emitido'       => 0,
        'fecha_limite_emision' => Carbon::today()->addMonths(6)->toDateString(),
        'activo'               => true,
        ...$atributos,
    ]);
}

function conCaiEncendido(): void
{
    laTienda()->update(['cai_activo' => true]);
}

function unaVentaFiscal(string $precio = '55.00'): Venta
{
    $sesion = turnoAbierto();
    $variante = unaVariante($precio);

    return cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, $precio)],
        idempotencyKey: Str::uuid()->toString(),
    );
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);
});

// ── Emisión ───────────────────────────────────────────────────────────────

it('sin CAI encendido la venta no lleva número fiscal', function (): void {
    $venta = unaVentaFiscal();

    expect($venta->numero_fiscal)->toBeNull()
        ->and($venta->esFiscal())->toBeFalse()
        // El correlativo interno existe igual: sirve para operar desde el día
        // uno, con CAI o sin él.
        ->and($venta->numero)->toBe('PRINCIPAL-000001');
});

it('con CAI encendido asigna el número fiscal en el formato del SAR', function (): void {
    conCaiEncendido();
    unCai();

    $venta = unaVentaFiscal();

    expect($venta->numero_fiscal)->toBe('000-001-01-00000001')
        ->and($venta->esFiscal())->toBeTrue()
        // Las dos series conviven: la interna y la fiscal.
        ->and($venta->numero)->toBe('PRINCIPAL-000001');
});

it('entrega números fiscales consecutivos', function (): void {
    conCaiEncendido();
    $cai = unCai();

    $sesion = turnoAbierto();
    $variante = unaVariante('50.00');
    $cajero = elCajero();

    $numeros = [];

    for ($i = 0; $i < 3; $i++) {
        $numeros[] = cobrador()->cobrar(
            sesion: $sesion,
            cajero: $cajero,
            lineas: [lineaDe($variante)],
            pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
            idempotencyKey: Str::uuid()->toString(),
        )->numero_fiscal;
    }

    expect($numeros)->toBe([
        '000-001-01-00000001',
        '000-001-01-00000002',
        '000-001-01-00000003',
    ])->and($cai->refresh()->ultimo_emitido)->toBe(3);
});

it('arranca en rango_desde aunque no sea 1', function (): void {
    conCaiEncendido();
    unCai(['rango_desde' => 5000, 'rango_hasta' => 5999]);

    expect(unaVentaFiscal()->numero_fiscal)->toBe('000-001-01-00005000');
});

// ── Los dos límites que impone el SAR ─────────────────────────────────────

it('se niega a cobrar si el CAI está encendido pero no hay ninguno cargado', function (): void {
    conCaiEncendido();

    expect(fn () => unaVentaFiscal())->toThrow(CaiException::class);

    // Y lo más importante: no se cobró NADA. Ni venta, ni correlativo quemado.
    expect(Venta::query()->count())->toBe(0);
});

it('se niega a emitir con un CAI vencido', function (): void {
    conCaiEncendido();
    unCai(['fecha_limite_emision' => Carbon::today()->subDay()->toDateString()]);

    expect(fn () => unaVentaFiscal())->toThrow(CaiException::class);
    expect(Venta::query()->count())->toBe(0);
});

it('emite hasta el último día de vigencia, inclusive', function (): void {
    conCaiEncendido();
    unCai(['fecha_limite_emision' => Carbon::today()->toDateString()]);

    // El día límite todavía autoriza: vence AL TERMINAR ese día, no al empezar.
    expect(unaVentaFiscal()->numero_fiscal)->toBe('000-001-01-00000001');
});

it('se niega a emitir cuando se acabó el rango autorizado', function (): void {
    conCaiEncendido();
    unCai(['rango_desde' => 1, 'rango_hasta' => 1, 'ultimo_emitido' => 1]);

    expect(fn () => unaVentaFiscal())->toThrow(CaiException::class);
    expect(Venta::query()->count())->toBe(0);
});

it('emite el último número del rango y recién ahí se cierra', function (): void {
    conCaiEncendido();
    $cai = unCai(['rango_desde' => 1, 'rango_hasta' => 2, 'ultimo_emitido' => 1]);

    expect(unaVentaFiscal()->numero_fiscal)->toBe('000-001-01-00000002')
        ->and($cai->refresh()->estaAgotado())->toBeTrue();
});

it('mide la vigencia contra HOY, aunque el turno siga abierto de días atrás (§7.5)', function (): void {
    /*
     * Antes se medía contra la apertura del turno: un turno abierto hace
     * cinco días seguía emitiendo facturas con un CAI vencido hace tres. Eso
     * es un documento que el SAR no reconoce (14-oct-2026).
     */
    conCaiEncendido();
    unCai(['fecha_limite_emision' => Carbon::today()->subDays(3)->toDateString()]);

    $sesion = turnoAbierto();
    $sesion->update(['fecha_operacion' => Carbon::today()->subDays(5)->toDateString()]);

    expect(fn () => cobrador()->cobrar(
        sesion: $sesion->refresh(),
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('50.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '50.00')],
        idempotencyKey: Str::uuid()->toString(),
    ))->toThrow(CaiException::class);

    expect(Venta::query()->count())->toBe(0);
});

// ── Avisos ────────────────────────────────────────────────────────────────

it('avisa antes de quedarse sin números, no después', function (): void {
    $cai = unCai(['rango_desde' => 1, 'rango_hasta' => 100, 'ultimo_emitido' => 51]);

    // Quedan 49: por debajo del umbral. Tramitar un CAI nuevo en el SAR lleva
    // días, así que enterarse con el rango en cero es enterarse tarde.
    expect($cai->disponibles())->toBe(49)
        ->and($cai->porAgotarse())->toBeTrue()
        ->and($cai->estaAgotado())->toBeFalse();

    $holgado = unCai(['punto_emision' => '002', 'ultimo_emitido' => 10, 'activo' => false]);

    expect($holgado->porAgotarse())->toBeFalse();
});

// ── El papel ──────────────────────────────────────────────────────────────

it('el ticket fiscal imprime CAI, rango y fecha límite', function (): void {
    conCaiEncendido();
    $cai = unCai();

    $this->actingAs(elCajero());
    $this->withoutVite();

    $venta = unaVentaFiscal();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('000-001-01-00000001')
        ->assertSee($cai->codigo)
        ->assertSee('000-001-01-00000100')
        ->assertSee($cai->fecha_limite_emision->format('d/m/Y'))
        ->assertDontSee('NO VÁLIDO PARA CRÉDITO FISCAL');
});

it('la reimpresión sale con el CAI que autorizó la venta, no con el vigente hoy', function (): void {
    conCaiEncendido();
    $viejo = unCai();

    $this->actingAs(elCajero());
    $this->withoutVite();

    $venta = unaVentaFiscal();
    $primera = (string) $this->get(route('venta.ticket', $venta))->getContent();

    // Se acaba el CAI y la tienda tramita otro. Meses después, la clienta
    // vuelve pidiendo una copia de su factura.
    $viejo->update(['activo' => false]);

    $nuevo = unCai([
        'codigo'        => 'FFFFFF-FFFFFF-FFFFFF-FFFFFF-FFFFFF-99',
        'punto_emision' => '002',
        'rango_desde'   => 1,
        'rango_hasta'   => 500,
    ]);

    $segunda = (string) $this->get(route('venta.ticket', $venta))->getContent();

    // Mismo papel. Un documento que salga con el CAI nuevo sobre un número de
    // la serie vieja es un documento que nunca existió.
    expect($segunda)->toBe($primera)
        ->and($segunda)->toContain($viejo->codigo)
        ->and($segunda)->not->toContain($nuevo->codigo);
});

it('el ticket interno sigue avisando que no da crédito fiscal', function (): void {
    $this->actingAs(elCajero());
    $this->withoutVite();

    $venta = unaVentaFiscal();

    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('NO VÁLIDO PARA CRÉDITO FISCAL');
});

it('encender el CAI hoy no vuelve fiscales los tickets de ayer', function (): void {
    $this->actingAs(elCajero());
    $this->withoutVite();

    $venta = unaVentaFiscal();

    conCaiEncendido();
    unCai();

    // El documento se juzga por el número que LLEVA, no por el toggle de hoy.
    $this->get(route('venta.ticket', $venta))
        ->assertOk()
        ->assertSee('NO VÁLIDO PARA CRÉDITO FISCAL');
});

// ── Integridad en la base ─────────────────────────────────────────────────

it('no deja dos CAI activos en la misma tienda', function (): void {
    unCai();

    // Lo hace cumplir un índice único parcial: dos CAI activos serían dos
    // series corriendo a la vez y números repetidos ante el SAR.
    expect(fn () => unCai(['punto_emision' => '002']))
        ->toThrow(QueryException::class);
});

it('rechaza un CAI con formato inválido', function (): void {
    expect(fn () => unCai(['codigo' => 'no-es-un-cai']))
        ->toThrow(QueryException::class);
});

it('rechaza un rango al revés', function (): void {
    expect(fn () => unCai(['rango_desde' => 500, 'rango_hasta' => 100]))
        ->toThrow(QueryException::class);
});

it('la factura imprime a nombre de quién salió, congelado', function (): void {
    conCaiEncendido();
    unCai();

    $this->actingAs(elCajero());
    $this->withoutVite();

    $cliente = Cliente::create([
        'nombre' => 'Inversiones La Ceiba S.A.',
        'rtn'    => '08011998501234',
        'activo' => true,
    ]);

    $sesion = turnoAbierto();
    $variante = unaVariante('115.00');

    $venta = cobrador()->cobrar(
        sesion: $sesion,
        cajero: elCajero(),
        lineas: [lineaDe($variante)],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '115.00')],
        idempotencyKey: Str::uuid()->toString(),
        cliente: $cliente,
    );

    $primera = (string) $this->get(route('venta.ticket', $venta))->getContent();

    // La empresa cambia de razón social DESPUÉS de la factura.
    $cliente->update(['nombre' => 'Grupo Ceiba Holdings S.A.']);

    $segunda = (string) $this->get(route('venta.ticket', $venta))->getContent();

    /*
     * Mismo papel. Una reimpresión con el nombre nuevo sobre un número viejo
     * es un documento que nunca existió (§8.4).
     */
    expect($segunda)->toBe($primera)
        ->and($segunda)->toContain('Inversiones La Ceiba S.A.')
        ->and($segunda)->toContain('08011998501234')
        ->and($segunda)->not->toContain('Grupo Ceiba Holdings');
});
