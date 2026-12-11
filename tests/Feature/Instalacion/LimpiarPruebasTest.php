<?php

declare(strict_types=1);

use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Models\CajaSesion;
use App\Models\Categoria;
use App\Models\CodigoBarra;
use App\Models\Correlativo;
use App\Models\MovimientoCredito;
use App\Models\Producto;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| DEJAR LA TIENDA EN CERO ANTES DE ABRIR (5-dic-2026)
|--------------------------------------------------------------------------
| "Dejemos limpio lo de la venta de prueba, que no quede registro."
*/

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);
});

function ventaDeEnsayo(CajaSesion $turno, string $precio = '13.00'): Venta
{
    return cobrador()->cobrar(
        sesion: $turno,
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante($precio))],
        pagos: [new PagoDeVenta(FormaPago::Credito, $precio)],
        idempotencyKey: Str::uuid()->toString(),
        nombreCliente: 'Cliente de prueba',
        dniCliente: '0801199012345',
    );
}

it('borra las ventas, los turnos y el kardex de prueba, y el primer ticket vuelve a ser el 000001', function (): void {
    $turno = turnoAbierto();
    $venta = ventaDeEnsayo($turno);
    $producto = Producto::query()->findOrFail($venta->lineas()->sole()->variante->producto_id);
    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '500.00');

    $this->artisan('pos:limpiar-pruebas', ['--force' => true, '--producto' => [$producto->nombre]])
        ->assertSuccessful();

    expect(Venta::query()->count())->toBe(0)
        ->and(CajaSesion::query()->count())->toBe(0)
        ->and(MovimientoCredito::query()->count())->toBe(0)
        ->and(Producto::withTrashed()->whereKey($producto->id)->exists())->toBeFalse()
        ->and(Correlativo::query()->sum('ultimo_numero'))->toBe(0);

    // Los libros siguen siendo append-only después de limpiar.
    $siguiente = ventaDeEnsayo(turnoAbierto());
    expect($siguiente->numero)->toEndWith('000001');
    expect(fn () => DB::table('movimientos_credito')->delete())->toThrow(QueryException::class);
});

it('no borra nada con un turno abierto', function (): void {
    ventaDeEnsayo(turnoAbierto());

    $this->artisan('pos:limpiar-pruebas', ['--force' => true])->assertFailed();

    expect(Venta::query()->count())->toBe(1);
});

it('no borra nada si ya hay ventas de hace más de una semana', function (): void {
    $turno = turnoAbierto();
    ventaDeEnsayo($turno)->update(['fecha_operacion' => now()->subDays(10)->toDateString()]);
    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '500.00');

    $this->artisan('pos:limpiar-pruebas', ['--force' => true])->assertFailed();

    expect(Venta::query()->count())->toBe(1);
});

it('con --todos-los-productos deja el catálogo vacío para volver a cargarlo desde Excel', function (): void {
    $turno = turnoAbierto();
    ventaDeEnsayo($turno);
    unaVariante('20.00');
    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '500.00');
    $categorias = Categoria::query()->count();

    $this->artisan('pos:limpiar-pruebas', ['--force' => true, '--todos-los-productos' => true])
        ->expectsOutputToContain('Importar desde Excel')
        ->assertSuccessful();

    expect(Producto::withTrashed()->count())->toBe(0)
        ->and(Variante::withTrashed()->count())->toBe(0)
        ->and(CodigoBarra::query()->count())->toBe(0)
        ->and(Venta::query()->count())->toBe(0)
        ->and(Categoria::query()->count())->toBe($categorias);
});

it('en la Mac de desarrollo (local) las ventas viejas no frenan la limpieza', function (): void {
    app()->detectEnvironment(fn (): string => 'local');

    $turno = turnoAbierto();
    ventaDeEnsayo($turno)->update(['fecha_operacion' => now()->subDays(10)->toDateString()]);
    app(CerrarCajaService::class)->cerrar($turno, elCajero(), '500.00');

    $this->artisan('pos:limpiar-pruebas', ['--force' => true])->assertSuccessful();

    expect(Venta::query()->count())->toBe(0);
});
