<?php

declare(strict_types=1);

use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\Rol;
use App\Filament\Pages\DeclaracionIsvPage;
use App\Filament\Pages\MenuDigitalPage;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Pages\ReportesPage;
use App\Filament\Resources\Cais\CaiResource;
use App\Filament\Resources\Entradas\EntradaResource;
use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Filament\Resources\Gastos\GastoResource;
use App\Filament\Resources\Kardex\KardexResource;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Resources\Proveedores\ProveedorResource;
use App\Filament\Resources\Tiendas\TiendaResource;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Filament\Resources\Ventas\VentaResource;
use App\Filament\Widgets\VentasDelDiaWidget;
use App\Models\User;
use App\Support\Permisos;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\RolesDeCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/*
|--------------------------------------------------------------------------
| ROLES DE LA CAFETERÍA (§9.G · §16)
|--------------------------------------------------------------------------
| La pregunta que estos tests contestan es una sola: ¿qué ve la cajera cuando
| entra? Sin ellos, un permiso mal asignado no se nota nunca — la pantalla
| simplemente está ahí, y quien no debía verla la ve todos los días.
|
| Se prueba lo que NO puede tanto como lo que sí. Un test que solo verifica
| que la dueña puede todo pasa igual con los permisos abiertos de par en par.
*/

/**
 * Los permisos los genera Shield con un comando; en los tests se crean a mano
 * los que hacen falta, con los MISMOS nombres que arma App\Support\Permisos.
 */
function generarPermisos(): void
{
    $claves = [
        Permisos::dePagina(PuntoDeVentaPage::class),
        Permisos::dePagina(ReportesPage::class),
        Permisos::dePagina(DeclaracionIsvPage::class),
        Permisos::dePagina(MenuDigitalPage::class),
        Permisos::deWidget(VentasDelDiaWidget::class),
        Permisos::anularVenta(),
        ...Permisos::gestionTotal('Venta'),
        ...Permisos::gestionTotal('CajaSesion'),
        ...Permisos::gestionTotal('Producto'),
        ...Permisos::gestionTotal('Tienda'),
        ...Permisos::gestionTotal('Cai'),
        ...Permisos::gestionTotal('Cliente'),
        ...Permisos::gestionTotal('TipoProducto'),
        ...Permisos::gestionTotal('GrupoModificador'),
        ...Permisos::gestionTotal('Categoria'),
        ...Permisos::gestionTotal('Marca'),
        ...Permisos::gestionTotal('Unidad'),
        ...Permisos::gestionTotal('User'),
        ...Permisos::gestionTotal('Entrada'),
        ...Permisos::gestionTotal('Existencia'),
        ...Permisos::gestionTotal('MovimientoInventario'),
        ...Permisos::gestionTotal('Gasto'),
        ...Permisos::gestionTotal('Proveedor'),
        Permisos::anularEntrada(),
        Permisos::ajustarExistencia(),
        Permisos::anularGasto(),
    ];

    foreach (array_unique($claves) as $clave) {
        Permission::firstOrCreate(['name' => $clave], ['guard_name' => 'web']);
    }
}

function unUsuarioCon(Rol $rol): User
{
    $usuario = User::factory()->create();
    $usuario->assignRole($rol->value);

    return $usuario;
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    generarPermisos();
    $this->seed(RolesDeCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');
});

// ── Los nombres de permiso ────────────────────────────────────────────────

it('arma los nombres con el separador y el caso de Shield', function (): void {
    /*
     * Si esto cambia, TODOS los permisos dejan de coincidir en silencio: las
     * pantallas se ven vacías y nadie sabe por qué. Por eso se afirma el
     * formato y no solo que "existe algo".
     */
    expect(Permisos::clave('viewAny', 'Venta'))->toBe('ViewAny:Venta')
        ->and(Permisos::dePagina(ReportesPage::class))->toBe('View:ReportesPage')
        ->and(Permisos::anularVenta())->toBe('Anular:Venta');
});

// ── La cajera ─────────────────────────────────────────────────────────────

it('la cajera entra al punto de venta', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(PuntoDeVentaPage::canAccess())->toBeTrue()
        ->and(VentaResource::canViewAny())->toBeTrue();
});

it('la cajera NO ve los reportes: ahí está el margen', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    // Una cajera no debería enterarse de cuánto gana la dueña por cada café
    // por abrir una pantalla.
    expect(ReportesPage::canAccess())->toBeFalse();
});

it('la cajera NO ve la declaración de ISV', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(DeclaracionIsvPage::canAccess())->toBeFalse();
});

it('la cajera NO toca el CAI ni las tiendas', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    // Tocar cualquiera de los dos cambia lo que sale impreso o lo que se cobra.
    expect(CaiResource::canViewAny())->toBeFalse()
        ->and(TiendaResource::canViewAny())->toBeFalse();
});

it('la cajera NO edita el catálogo', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(ProductoResource::canViewAny())->toBeFalse();
});

it('la cajera NO puede anular una venta', function (): void {
    $cajera = unUsuarioCon(Rol::Cajera);

    // Queda con nombre, hora y motivo —eso lo exige el servicio— pero que
    // además haga falta la dueña es el punto.
    expect($cajera->can(Permisos::anularVenta()))->toBeFalse();
});

it('la cajera NO ve el botón de anular, ni en el listado ni en el detalle', function (): void {
    $venta = cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('55.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $this->actingAs(unUsuarioCon(Rol::Cajera));

    // El botón tiene que no EXISTIR para ella, no existir y fallar al tocarlo.
    Livewire::test(ListVentas::class)
        ->assertTableActionHidden('anular', $venta);

    Livewire::test(ViewVenta::class, ['record' => $venta->getRouteKey()])
        ->assertActionHidden('anular');
});

it('la dueña ve el botón de anular en el detalle', function (): void {
    $venta = cobrador()->cobrar(
        sesion: turnoAbierto(),
        cajero: elCajero(),
        lineas: [lineaDe(unaVariante('55.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $this->actingAs(unUsuarioCon(Rol::Duena));

    Livewire::test(ViewVenta::class, ['record' => $venta->getRouteKey()])
        ->assertActionVisible('anular');
});

it('la cajera NO ve el inventario: las existencias muestran el costo (§9.E7)', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(ExistenciaResource::canViewAny())->toBeFalse()
        ->and(EntradaResource::canViewAny())->toBeFalse()
        ->and(KardexResource::canViewAny())->toBeFalse()
        ->and(unUsuarioCon(Rol::Cajera)->can(Permisos::ajustarExistencia()))->toBeFalse();
});

it('la cajera ve las ventas pero no las borra', function (): void {
    $cajera = unUsuarioCon(Rol::Cajera);

    expect($cajera->can(Permisos::clave('viewAny', 'Venta')))->toBeTrue()
        ->and($cajera->can(Permisos::clave('delete', 'Venta')))->toBeFalse();
});

// ── La dueña ──────────────────────────────────────────────────────────────

it('la dueña ve todo lo que la cajera, y además el dinero desde arriba', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Duena));

    expect(PuntoDeVentaPage::canAccess())->toBeTrue()
        ->and(ReportesPage::canAccess())->toBeTrue()
        ->and(DeclaracionIsvPage::canAccess())->toBeTrue()
        ->and(CaiResource::canViewAny())->toBeTrue()
        ->and(ProductoResource::canViewAny())->toBeTrue();
});

it('la dueña puede anular', function (): void {
    expect(unUsuarioCon(Rol::Duena)->can(Permisos::anularVenta()))->toBeTrue();
});

it('la dueña NO borra productos: se desactivan', function (): void {
    // Borrar un producto que ya se vendió deja líneas de venta apuntando a la
    // nada. Se desactiva, y para eso alcanza con editar.
    $duena = unUsuarioCon(Rol::Duena);

    expect($duena->can(Permisos::clave('update', 'Producto')))->toBeTrue()
        ->and($duena->can(Permisos::clave('delete', 'Producto')))->toBeFalse();
});

it('la dueña sí borra categorías, marcas y unidades', function (): void {
    $duena = unUsuarioCon(Rol::Duena);

    // Todavía no dejaron rastro en una venta.
    expect($duena->can(Permisos::clave('delete', 'Categoria')))->toBeTrue()
        ->and($duena->can(Permisos::clave('delete', 'Marca')))->toBeTrue()
        ->and($duena->can(Permisos::clave('delete', 'Unidad')))->toBeTrue();
});

it('la dueña registra entradas, ajusta lo contado y lee el kardex', function (): void {
    $duena = unUsuarioCon(Rol::Duena);
    $this->actingAs($duena);

    expect(EntradaResource::canViewAny())->toBeTrue()
        ->and(EntradaResource::canCreate())->toBeTrue()
        ->and(ExistenciaResource::canViewAny())->toBeTrue()
        ->and(KardexResource::canViewAny())->toBeTrue()
        ->and($duena->can(Permisos::anularEntrada()))->toBeTrue()
        ->and($duena->can(Permisos::ajustarExistencia()))->toBeTrue();
});

it('la dueña registra y anula gastos; la cajera ni los ve', function (): void {
    $duena = unUsuarioCon(Rol::Duena);
    $this->actingAs($duena);

    expect(GastoResource::canViewAny())->toBeTrue()
        ->and(GastoResource::canCreate())->toBeTrue()
        ->and($duena->can(Permisos::anularGasto()))->toBeTrue()
        ->and($duena->can(Permisos::clave('delete', 'Gasto')))->toBeFalse();

    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(GastoResource::canViewAny())->toBeFalse();
});

it('la dueña gestiona proveedores pero no los borra; la cajera ni los ve', function (): void {
    $duena = unUsuarioCon(Rol::Duena);
    $this->actingAs($duena);

    expect(ProveedorResource::canViewAny())->toBeTrue()
        ->and(ProveedorResource::canCreate())->toBeTrue()
        ->and($duena->can(Permisos::clave('update', 'Proveedor')))->toBeTrue()
        // Un proveedor con compras deja entradas apuntando a él: se desactiva.
        ->and($duena->can(Permisos::clave('delete', 'Proveedor')))->toBeFalse();

    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(ProveedorResource::canViewAny())->toBeFalse();
});

it('ni la dueña edita ni borra una entrada: se anula', function (): void {
    $duena = unUsuarioCon(Rol::Duena);

    expect($duena->can(Permisos::clave('update', 'Entrada')))->toBeFalse()
        ->and($duena->can(Permisos::clave('delete', 'Entrada')))->toBeFalse();
});

it('la dueña da de alta a su cajera', function (): void {
    expect(unUsuarioCon(Rol::Duena)->can(Permisos::clave('create', 'User')))->toBeTrue();
});

// ── Quien no tiene rol ────────────────────────────────────────────────────

it('un usuario sin rol no entra a ninguna pantalla', function (): void {
    $this->actingAs(User::factory()->create());

    /*
     * El caso que de verdad importa: alguien creado a mano, sin rol asignado.
     * Si el sistema fallara "abierto", ese usuario vería todo.
     */
    expect(PuntoDeVentaPage::canAccess())->toBeFalse()
        ->and(ReportesPage::canAccess())->toBeFalse()
        ->and(VentaResource::canViewAny())->toBeFalse();
});

// ── El seeder ─────────────────────────────────────────────────────────────

it('el seeder es idempotente', function (): void {
    $this->seed(RolesDeCafeteriaSeeder::class);
    $this->seed(RolesDeCafeteriaSeeder::class);

    expect(Role::where('name', Rol::Cajera->value)->count())->toBe(1);
});

it('no revienta si Shield todavía no generó un permiso', function (): void {
    Permission::query()->where('name', Permisos::dePagina(ReportesPage::class))->delete();

    // Avisa cuál falta en vez de tirar una excepción de Spatie que no dice
    // nada. Que el rol quede incompleto es mejor que un seed que no corre.
    $this->seed(RolesDeCafeteriaSeeder::class);

    expect(unUsuarioCon(Rol::Duena)->can(Permisos::dePagina(DeclaracionIsvPage::class)))->toBeTrue();
});
