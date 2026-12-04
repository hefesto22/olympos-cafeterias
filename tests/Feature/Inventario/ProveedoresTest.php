<?php

declare(strict_types=1);

use App\Domain\Inventario\LineaDeEntrada;
use App\Filament\Resources\Entradas\Pages\CreateEntrada;
use App\Filament\Resources\Entradas\Pages\ListEntradas;
use App\Filament\Resources\Proveedores\Pages\ManageProveedores;
use App\Models\Categoria;
use App\Models\Entrada;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Inventario\AnularEntradaService;
use App\Services\Inventario\RegistrarEntradaService;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| CATÁLOGO DE PROVEEDORES (3-dic-2026)
|--------------------------------------------------------------------------
| "Controlar inventario, proveedores y compras". Con el proveedor como texto
| suelto, "Distribuidora Occidente" y "distribuidora occidente" eran dos y el
| historial no sumaba. Ahora cada entrada apunta a uno del catálogo, y guarda
| además el nombre congelado (§8.4).
*/

function mercaderiaDeProveedor(string $nombre = 'Aceite Clover 1 L'): Variante
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'articulo')->firstOrFail()->id,
        'categoria_id'     => Categoria::where('slug', 'gaseosas')->firstOrFail()->id,
        'unidad_id'        => Unidad::where('nombre', 'Unidad')->firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre).'-'.Str::lower(Str::random(4)),
        'activo'           => true,
    ]);

    return Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::random(8)),
        'clave_atributos'     => '',
        'precio_venta'        => '60.00',
        'costo'               => '0',
        'tasa_isv'            => '0.1500',
        'controla_existencia' => true,
        'activo'              => true,
    ]);
}

function compraA(?string $proveedor, ?int $proveedorId = null, string $costo = '40.00'): Entrada
{
    return app(RegistrarEntradaService::class)->registrar(
        tienda: laTienda(),
        usuario: elCajero(),
        fecha: Carbon::today(),
        lineas: [new LineaDeEntrada(mercaderiaDeProveedor()->id, '10', $costo)],
        proveedor: $proveedor,
        proveedorId: $proveedorId,
    );
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilAbarroteriaSeeder::class);
    config(['pos.negocio' => 'abarroteria']);

    Filament::setCurrentPanel('admin');
    $this->actingAs(elCajero());
});

it('el primer nombre nuevo en una entrada crea el proveedor y la liga', function (): void {
    $entrada = compraA('Distribuidora del Occidente');

    $proveedor = Proveedor::query()->sole();

    expect($proveedor->nombre)->toBe('Distribuidora del Occidente')
        ->and($entrada->proveedor_id)->toBe($proveedor->id)
        ->and($entrada->proveedor)->toBe('Distribuidora del Occidente');
});

it('el mismo nombre escrito distinto es el mismo proveedor', function (): void {
    $primera = compraA('Distribuidora del Occidente');
    $segunda = compraA('  distribuidora   DEL occidente ');

    expect(Proveedor::query()->count())->toBe(1)
        ->and($segunda->proveedor_id)->toBe($primera->proveedor_id)
        // El snapshot lleva el nombre del catálogo, no lo que se tecleó.
        ->and($segunda->proveedor)->toBe('Distribuidora del Occidente');
});

it('elegido de la lista, la entrada lleva ese proveedor', function (): void {
    $clover = Proveedor::create(['nombre' => 'Aceites Clover']);

    $entrada = compraA(null, proveedorId: $clover->id);

    expect($entrada->proveedor_id)->toBe($clover->id)
        ->and($entrada->proveedor)->toBe('Aceites Clover');
});

it('una entrada sin proveedor sigue siendo válida', function (): void {
    $entrada = compraA(null);

    expect($entrada->proveedor_id)->toBeNull()
        ->and($entrada->proveedor)->toBeNull()
        ->and(Proveedor::query()->count())->toBe(0);
});

it('corregir el nombre en el catálogo no reescribe las entradas viejas (§8.4)', function (): void {
    $entrada = compraA('Distribuidora Ocidente');

    Proveedor::query()->sole()->update(['nombre' => 'Distribuidora Occidente']);

    expect($entrada->refresh()->proveedor)->toBe('Distribuidora Ocidente');
});

it('la lista suma lo comprado a cada proveedor, sin las entradas anuladas', function (): void {
    $clover = Proveedor::create(['nombre' => 'Aceites Clover']);

    compraA(null, $clover->id, costo: '40.00');                      // 400.00
    compraA(null, $clover->id, costo: '41.00');                      // 410.00
    $anulada = compraA(null, $clover->id, costo: '99.00');           // no cuenta
    app(AnularEntradaService::class)->anular($anulada, elCajero(), 'Se registró dos veces');

    $fila = Livewire::test(ManageProveedores::class)
        ->assertCanSeeTableRecords([$clover])
        ->instance()
        ->getTableRecords()
        ->first();

    expect($fila->compras_count)->toBe(2)
        ->and((string) $fila->compras_sum_total)->toBe('810.00');
});

it('desde el proveedor se llega a sus compras', function (): void {
    $clover = Proveedor::create(['nombre' => 'Aceites Clover']);
    $deClover = compraA(null, $clover->id);
    $deOtro = compraA('Distribuidora del Occidente');

    Livewire::test(ListEntradas::class)
        ->filterTable('proveedor_id', $clover->id)
        ->assertCanSeeTableRecords([$deClover])
        ->assertCanNotSeeTableRecords([$deOtro]);
});

it('el formulario de entrada crea un proveedor nuevo sin salir de la entrada', function (): void {
    $aceite = mercaderiaDeProveedor();

    Livewire::test(CreateEntrada::class)
        ->callFormComponentAction('proveedor_id', 'createOption', [
            'nombre'   => 'Distribuidora del Norte',
            'telefono' => '9876-5432',
        ])
        ->fillForm([
            'fecha_operacion' => Carbon::today()->toDateString(),
            'lineas'          => [
                ['variante_id' => $aceite->id, 'cantidad' => '6', 'costo_unitario' => '40.00'],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $proveedor = Proveedor::query()->sole();

    expect($proveedor->nombre)->toBe('Distribuidora del Norte')
        ->and(Entrada::query()->sole()->proveedor_id)->toBe($proveedor->id);
});

it('la migración liga las entradas viejas a su proveedor, juntando las variantes del nombre', function (): void {
    // Entradas con la forma de antes: solo el texto, sin proveedor_id.
    $viejas = collect(['Distribuidora Occidente', 'distribuidora  occidente', 'Embotelladora'])
        ->map(fn (string $nombre): Entrada => tap(compraA(null), fn (Entrada $e) => DB::table('entradas')
            ->where('id', $e->id)
            ->update(['proveedor' => $nombre, 'proveedor_id' => null])));

    $migracion = require database_path('migrations/2026_12_03_100200_create_proveedores_table.php');
    $migracion->vincularLoQueYaExiste();
    $migracion->vincularLoQueYaExiste();   // dos veces no duplica

    $ligadas = $viejas->map(fn (Entrada $e): ?int => $e->refresh()->proveedor_id);

    expect(Proveedor::query()->count())->toBe(2)
        ->and($ligadas[0])->not->toBeNull()
        ->and($ligadas[1])->toBe($ligadas[0])
        ->and($ligadas[2])->not->toBe($ligadas[0]);
});

it('la base no deja dos proveedores con el mismo nombre (§9.C4)', function (): void {
    Proveedor::create(['nombre' => 'Aceites Clover']);

    expect(fn () => DB::transaction(fn () => DB::table('proveedores')->insert([
        'nombre'     => 'ACEITES CLOVER',
        'activo'     => true,
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'proveedores_nombre_unico');
});
