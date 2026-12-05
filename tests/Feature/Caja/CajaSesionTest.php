<?php

declare(strict_types=1);

use App\Domain\Exceptions\CajaException;
use App\Domain\Exceptions\CorrelativoException;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Enums\TipoCorrelativo;
use App\Models\CajaSesion;
use App\Models\Correlativo;
use App\Models\PagoVenta;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Venta;
use App\Services\Caja\AbrirCajaService;
use App\Services\Caja\CerrarCajaService;
use App\Services\Venta\SiguienteCorrelativoService;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| CAJA Y CORRELATIVOS
|--------------------------------------------------------------------------
| Acá se custodia dinero ajeno. Estos tests protegen tres cosas que fallan en
| silencio y se descubren tarde: dos turnos abiertos a la vez, un correlativo
| duplicado, y un arqueo que no detecta faltantes.
*/

function tienda(): Tienda
{
    return Tienda::query()->firstOrFail();
}

/**
 * La misma persona en todo el test (5-dic-2026): el turno es de quien lo abre,
 * y lo cierra ella.
 */
function cajera(): User
{
    return User::query()->where('email', 'cajera.de.caja@olympo.test')->first()
        ?? User::factory()->create(['email' => 'cajera.de.caja@olympo.test']);
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
});

// ── Apertura ──────────────────────────────────────────────────────────────

it('abre el turno con su fondo inicial', function (): void {
    $sesion = app(AbrirCajaService::class)->abrir(tienda(), cajera(), '500.00');

    expect($sesion->estaAbierta())->toBeTrue()
        ->and((string) $sesion->monto_apertura)->toBe('500.00')
        ->and($sesion->cerrada_en)->toBeNull();
});

it('impide abrir un segundo turno en la misma tienda (§8.7 #8)', function (): void {
    $servicio = app(AbrirCajaService::class);
    $servicio->abrir(tienda(), cajera(), '500.00');

    expect(fn () => $servicio->abrir(tienda(), cajera(), '300.00'))
        ->toThrow(CajaException::class);
});

it('la base rechaza dos turnos abiertos aunque PHP no valide', function (): void {
    app(AbrirCajaService::class)->abrir(tienda(), cajera(), '500.00');

    // Insert crudo, saltándose el Service: el índice único parcial
    // `WHERE estado = 'abierta'` es el que de verdad protege. Una validación en
    // PHP pierde la carrera cuando llegan dos requests al mismo milisegundo.
    expect(fn () => CajaSesion::create([
        'tienda_id'       => tienda()->id,
        'usuario_id'      => cajera()->id,
        'fecha_operacion' => Carbon::now()->toDateString(),
        'abierta_en'      => Carbon::now(),
        'monto_apertura'  => '100.00',
        'estado'          => 'abierta',
    ]))->toThrow(QueryException::class);
});

it('deja abrir un turno nuevo después de cerrar el anterior', function (): void {
    $abrir = app(AbrirCajaService::class);

    $primera = $abrir->abrir(tienda(), cajera(), '500.00');
    app(CerrarCajaService::class)->cerrar($primera, cajera(), '500.00');

    expect($abrir->abrir(tienda(), cajera(), '300.00')->estaAbierta())->toBeTrue();
});

it('rechaza un fondo inicial negativo', function (): void {
    expect(fn () => app(AbrirCajaService::class)->abrir(tienda(), cajera(), '-1.00'))
        ->toThrow(CajaException::class);
});

// ── Cierre a ciegas ───────────────────────────────────────────────────────

it('calcula la diferencia del arqueo contra lo esperado', function (): void {
    $sesion = app(AbrirCajaService::class)->abrir(tienda(), cajera(), '500.00');

    ventaCobradaCon($sesion, FormaPago::Efectivo, '250.00');
    ventaCobradaCon($sesion, FormaPago::Tarjeta, '400.00');

    // La cajera contó 730 y debería haber 750: faltan 20.
    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, cajera(), '730.00');

    expect((string) $cerrada->total_efectivo)->toBe('250.00')
        ->and((string) $cerrada->total_tarjeta)->toBe('400.00')
        ->and($cerrada->efectivoEsperado())->toBe('750.00')
        ->and((string) $cerrada->diferencia)->toBe('-20.00')
        ->and($cerrada->estaAbierta())->toBeFalse();
});

it('no cuenta las ventas anuladas en el arqueo', function (): void {
    $sesion = app(AbrirCajaService::class)->abrir(tienda(), cajera(), '0.00');

    ventaCobradaCon($sesion, FormaPago::Efectivo, '100.00');
    ventaCobradaCon($sesion, FormaPago::Efectivo, '80.00', EstadoVenta::Anulada);

    // El dinero de una venta anulada se devolvió: no está en la caja.
    $cerrada = app(CerrarCajaService::class)->cerrar($sesion, cajera(), '100.00');

    expect((string) $cerrada->total_efectivo)->toBe('100.00')
        ->and((string) $cerrada->diferencia)->toBe('0.00');
});

it('no deja cerrar dos veces el mismo turno', function (): void {
    $sesion = app(AbrirCajaService::class)->abrir(tienda(), cajera(), '100.00');
    $servicio = app(CerrarCajaService::class);
    $servicio->cerrar($sesion, cajera(), '100.00');

    expect(fn () => $servicio->cerrar($sesion, cajera(), '100.00'))
        ->toThrow(CajaException::class);
});

// ── Correlativos ──────────────────────────────────────────────────────────

it('entrega números consecutivos con prefijo y relleno', function (): void {
    // El prefijo sale del código de la tienda, que TiendaSeeder ya configuró.
    $servicio = app(SiguienteCorrelativoService::class);

    $numeros = DB::transaction(fn (): array => [
        $servicio->tomar(tienda(), TipoCorrelativo::Ticket),
        $servicio->tomar(tienda(), TipoCorrelativo::Ticket),
        $servicio->tomar(tienda(), TipoCorrelativo::Ticket),
    ]);

    expect($numeros)->toBe(['PRINCIPAL-000001', 'PRINCIPAL-000002', 'PRINCIPAL-000003']);
});

/*
 * La guarda de "no entregar correlativos fuera de una transacción" NO se puede
 * probar acá: RefreshDatabase envuelve cada test de Feature en una transacción,
 * así que DB::transactionLevel() ya vale 1 y la guarda nunca se dispara.
 * Ese test vive en tests/Unit/Services/CorrelativoFueraDeTransaccionTest.php,
 * donde no hay transacción envolvente. No moverlo de vuelta.
 */

it('falla ruidosamente si alguien borró el correlativo de la tienda', function (): void {
    // TiendaSeeder lo deja configurado, así que para reproducir la condición
    // hay que borrarlo. El caso importa: sin correlativo NO se puede numerar
    // un documento, y eso tiene que gritar, no cobrar con el número en blanco.
    Correlativo::query()
        ->where('tienda_id', tienda()->id)
        ->where('tipo', TipoCorrelativo::Ticket)
        ->delete();

    expect(fn () => DB::transaction(
        fn () => app(SiguienteCorrelativoService::class)->tomar(tienda(), TipoCorrelativo::Ticket)
    ))->toThrow(CorrelativoException::class);
});

it('cada tipo de documento lleva su propia secuencia', function (): void {
    $servicio = app(SiguienteCorrelativoService::class);

    DB::transaction(function () use ($servicio): void {
        $servicio->tomar(tienda(), TipoCorrelativo::Ticket);
        $servicio->tomar(tienda(), TipoCorrelativo::Ticket);
    });

    [$ticket, $compra] = DB::transaction(fn (): array => [
        $servicio->tomar(tienda(), TipoCorrelativo::Ticket),
        $servicio->tomar(tienda(), TipoCorrelativo::Compra),
    ]);

    // Mismo prefijo de tienda, contadores INDEPENDIENTES: el ticket va por el
    // tercero y la compra recién arranca.
    expect($ticket)->toBe('PRINCIPAL-000003')
        ->and($compra)->toBe('PRINCIPAL-000001');
});

/**
 * Venta mínima ya cobrada, para poder probar el arqueo sin el motor de venta.
 */
function ventaCobradaCon(
    CajaSesion $sesion,
    FormaPago $forma,
    string $monto,
    EstadoVenta $estado = EstadoVenta::Cobrada,
): Venta {
    $venta = Venta::create([
        'tienda_id'        => $sesion->tienda_id,
        'caja_sesion_id'   => $sesion->id,
        'cajero_id'        => $sesion->usuario_id,
        'numero'           => 'TMP-'.Str::random(8),
        'fecha_operacion'  => $sesion->fecha_operacion,
        'subtotal'         => $monto,
        'total'            => $monto,
        'estado'           => $estado,
        'anulada_en'       => $estado === EstadoVenta::Anulada ? Carbon::now() : null,
        'motivo_anulacion' => $estado === EstadoVenta::Anulada ? 'Prueba' : null,
    ]);

    PagoVenta::create([
        'venta_id'   => $venta->id,
        'forma_pago' => $forma,
        'monto'      => $monto,
    ]);

    return $venta;
}

it('deja la tienda LISTA PARA VENDER al instalarla', function (): void {
    // Regresión: TiendaSeeder creaba la tienda sin correlativos, así que la
    // caja abría, el total se calculaba, y al confirmar la venta reventaba.
    // Instalar una tienda que no puede vender no es instalar nada.
    $servicio = app(SiguienteCorrelativoService::class);

    $numero = DB::transaction(
        fn (): string => $servicio->tomar(tienda(), TipoCorrelativo::Ticket)
    );

    expect($numero)->toBe('PRINCIPAL-000001');
});
