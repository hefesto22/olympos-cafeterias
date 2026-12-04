<?php

declare(strict_types=1);

use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Models\Categoria;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Inventario\KardexService;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| DOS CAJAS, LA ÚLTIMA UNIDAD (§5 · §9.D5 · §16)
|--------------------------------------------------------------------------
| El escenario de prueba, no la excepción: dos ventas del último artículo al
| mismo tiempo. Una gana; la otra recibe un error de dominio, nunca una
| existencia en −1 que nadie autorizó.
|
| No puede vivir en Feature: RefreshDatabase mete todo en UNA transacción sin
| confirmar, y la segunda conexión —la "otra caja"— no vería nada. Acá los
| datos se confirman de verdad, se usan dos conexiones reales a Postgres, y al
| final se vacían todas las tablas para devolver la base tal como la deja
| migrate:fresh. El resto de la suite no se entera.
*/

uses(TestCase::class);

const OTRA_CAJA = 'pgsql_otra_caja';

beforeEach(function (): void {
    $this->artisan('migrate:fresh');

    config(['database.connections.'.OTRA_CAJA => config('database.connections.'.DB::getDefaultConnection())]);
});

afterEach(function (): void {
    DB::purge(OTRA_CAJA);

    $tablas = DB::table('pg_tables')
        ->whereRaw('schemaname = current_schema()')
        ->where('tablename', '<>', 'migrations')
        ->pluck('tablename')
        ->map(static fn (mixed $tabla): string => '"'.(string) $tabla.'"')
        ->all();

    DB::statement('TRUNCATE '.implode(', ', $tablas).' RESTART IDENTITY CASCADE');
});

it('la segunda caja espera el bloqueo y, al entrar, ve cero y se detiene', function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);

    /** @var Tienda $tienda */
    $tienda = Tienda::query()->firstOrFail();
    $tienda->update(['permitir_existencia_negativa' => false]);
    $usuario = User::factory()->create();

    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'abarrotes')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => 'Aceite Clover 750 ml',
        'slug'             => 'aceite-clover-750',
        'activo'           => true,
    ]);

    $aceite = Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => 'ACEITE-750',
        'clave_atributos'     => '',
        'precio_venta'        => '68.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);

    // Queda UNA en el estante. Confirmada: la otra conexión la tiene que ver.
    app(RegistrarEntradaService::class)->registrar($tienda, $usuario, Carbon::today(), [new LineaDeEntrada($aceite->id, '1', '52.00')]);

    // ── Caja 1 vende la última y todavía NO confirma ──────────────────────
    DB::beginTransaction();
    app(KardexService::class)->salida($tienda, $aceite, '1', Carbon::today(), $usuario, null);

    $original = DB::getDefaultConnection();
    DB::connection(OTRA_CAJA)->statement("SET lock_timeout = '500ms'");

    try {
        DB::setDefaultConnection(OTRA_CAJA);

        /*
         * ── Caja 2 vende lo mismo, por el servicio real, mientras la 1 no
         * confirma. Tiene que quedarse ESPERANDO en la lectura con FOR UPDATE:
         * si leyera sin bloquear, vería el 1 viejo, y al entrar descontaría
         * otra vez. El lock_timeout corta la espera para poder afirmarlo, y el
         * SQL del error dice dónde esperó.
         */
        try {
            DB::transaction(fn () => app(KardexService::class)->salida($tienda, $aceite, '1', Carbon::today(), $usuario, null));
            $this->fail('La segunda caja no esperó el bloqueo de la primera.');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('lock timeout')
                ->and(mb_strtolower($e->getSql()))->toContain('for update');
        }

        // ── Caja 1 confirma ───────────────────────────────────────────────
        DB::setDefaultConnection($original);
        DB::commit();

        // ── Caja 2 reintenta: re-lee ADENTRO, ve cero y se detiene ────────
        DB::setDefaultConnection(OTRA_CAJA);

        expect(fn () => DB::transaction(
            fn () => app(KardexService::class)->salida($tienda, $aceite, '1', Carbon::today(), $usuario, null)
        ))->toThrow(InventarioException::class, 'el sistema tiene 0 y se piden 1');
    } finally {
        DB::setDefaultConnection($original);

        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    $existencia = Existencia::query()->where('variante_id', $aceite->id)->firstOrFail();

    expect($existencia->cantidad)->toBe('0.000')
        ->and($existencia->valor)->toBe('0.00')
        // La entrada y UNA salida. La segunda caja no dejó rastro.
        ->and(MovimientoInventario::query()->count())->toBe(2);
});
