<?php

declare(strict_types=1);

use App\Domain\Venta\PagoDeVenta;
use App\Enums\FormaPago;
use App\Enums\Rol;
use App\Filament\Pages\DeclaracionIsvPage;
use App\Filament\Pages\MenuDigitalPage;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Pages\ReportesPage;
use App\Filament\Resources\ActivityLogResource;
use App\Filament\Resources\Cais\CaiResource;
use App\Filament\Resources\Cajas\CajaResource;
use App\Filament\Resources\Categorias\CategoriaResource;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Filament\Resources\Creditos\CreditoResource;
use App\Filament\Resources\Devoluciones\DevolucionResource;
use App\Filament\Resources\Entradas\EntradaResource;
use App\Filament\Resources\Existencias\ExistenciaResource;
use App\Filament\Resources\Gastos\GastoResource;
use App\Filament\Resources\Kardex\KardexResource;
use App\Filament\Resources\Marcas\MarcaResource;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Resources\Proveedores\ProveedorResource;
use App\Filament\Resources\Tiendas\TiendaResource;
use App\Filament\Resources\TiposProducto\TipoProductoResource;
use App\Filament\Resources\Unidades\UnidadResource;
use App\Filament\Resources\Users\Schemas\UserForm;
use App\Filament\Resources\Users\UserResource;
use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Filament\Resources\Ventas\VentaResource;
use App\Filament\Widgets\AvisosWidget;
use App\Filament\Widgets\MasVendidosDeLaSemanaWidget;
use App\Filament\Widgets\VentasDelDiaWidget;
use App\Models\User;
use App\Services\Caja\AbrirCajaService;
use App\Support\Permisos;
use Database\Seeders\CaiDemoSeeder;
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
        Permisos::deWidget(AvisosWidget::class),
        Permisos::deWidget(MasVendidosDeLaSemanaWidget::class),
        Permisos::anularVenta(),
        Permisos::devolverVenta(),
        ...Permisos::gestionTotal('Devolucion'),
        ...Permisos::gestionTotal('Lote'),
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
        // 5-dic-2026: administrar todas las cajas y sus ventas.
        Permisos::revisarCaja(),
        ...Permisos::gestionTotal('Caja'),
        Permisos::anularGasto(),
        ...Permisos::gestionTotal('Activity'),
        // 5-dic-2026: fiado y abonos.
        Permisos::verCredito(),
        Permisos::abonarCredito(),
        Permisos::anularAbono(),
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

it('la cajera registra y edita productos, pero no los borra (5-dic-2026)', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(ProductoResource::canViewAny())->toBeTrue()
        ->and(ProductoResource::canCreate())->toBeTrue()
        ->and(auth()->user()?->can(Permisos::clave('update', 'Producto')))->toBeTrue()
        ->and(auth()->user()?->can(Permisos::clave('delete', 'Producto')))->toBeFalse();
});

it('la cajera NO puede anular una venta', function (): void {
    $cajera = unUsuarioCon(Rol::Cajera);

    // Queda con nombre, hora y motivo —eso lo exige el servicio— pero que
    // además haga falta la dueña es el punto.
    expect($cajera->can(Permisos::anularVenta()))->toBeFalse();
});

it('la cajera NO ve el botón de anular, ni en el listado ni en el detalle', function (): void {
    // 5-dic-2026: la cajera solo ve lo que vendió ELLA, así que la venta es suya.
    $cajera = unUsuarioCon(Rol::Cajera);

    $venta = cobrador()->cobrar(
        sesion: app(AbrirCajaService::class)->abrir(laTienda(), $cajera, '500.00'),
        cajero: $cajera,
        lineas: [lineaDe(unaVariante('55.00'))],
        pagos: [new PagoDeVenta(FormaPago::Efectivo, '55.00')],
        idempotencyKey: Str::uuid()->toString(),
    );

    $this->actingAs($cajera);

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

it('la cajera lleva todo el inventario: entradas, proveedores, existencias y kardex (5-dic-2026)', function (): void {
    $cajera = unUsuarioCon(Rol::Cajera);
    $this->actingAs($cajera);

    // "También todo lo de inventario y catálogo."
    expect(EntradaResource::canViewAny())->toBeTrue()
        ->and(EntradaResource::canCreate())->toBeTrue()
        ->and($cajera->can(Permisos::anularEntrada()))->toBeTrue()
        ->and($cajera->can(Permisos::clave('create', 'Proveedor')))->toBeTrue()
        ->and(ExistenciaResource::canViewAny())->toBeTrue()
        ->and(KardexResource::canViewAny())->toBeTrue()
        ->and($cajera->can(Permisos::ajustarExistencia()))->toBeTrue()
        ->and(CategoriaResource::canCreate())->toBeTrue();
});

it('la cajera ve las ventas pero no las borra', function (): void {
    $cajera = unUsuarioCon(Rol::Cajera);

    expect($cajera->can(Permisos::clave('viewAny', 'Venta')))->toBeTrue()
        ->and($cajera->can(Permisos::clave('delete', 'Venta')))->toBeFalse();
});

// ── El administrador (5-dic-2026, supermercado) ──────────────────────────

it('el administrador vende, anula, devuelve y cierra el turno de otra cajera', function (): void {
    $administrador = unUsuarioCon(Rol::Administrador);
    $this->actingAs($administrador);

    expect(PuntoDeVentaPage::canAccess())->toBeTrue()
        ->and(VentaResource::canViewAny())->toBeTrue()
        ->and(DevolucionResource::canViewAny())->toBeTrue()
        ->and($administrador->can(Permisos::anularVenta()))->toBeTrue()
        ->and($administrador->can(Permisos::devolverVenta()))->toBeTrue()
        ->and($administrador->can(Permisos::revisarCaja()))->toBeTrue();
});

it('el administrador lleva el catálogo y el inventario completo', function (): void {
    $administrador = unUsuarioCon(Rol::Administrador);
    $this->actingAs($administrador);

    expect(ProductoResource::canCreate())->toBeTrue()
        ->and(CategoriaResource::canCreate())->toBeTrue()
        ->and(UnidadResource::canCreate())->toBeTrue()
        ->and(TipoProductoResource::canCreate())->toBeTrue()
        ->and(EntradaResource::canCreate())->toBeTrue()
        ->and(ProveedorResource::canCreate())->toBeTrue()
        ->and(ExistenciaResource::canViewAny())->toBeTrue()
        ->and(KardexResource::canViewAny())->toBeTrue()
        ->and($administrador->can(Permisos::anularEntrada()))->toBeTrue()
        ->and($administrador->can(Permisos::ajustarExistencia()))->toBeTrue()
        // Un producto vendido no se borra: se desactiva (igual que la dueña).
        ->and($administrador->can(Permisos::clave('delete', 'Producto')))->toBeFalse();
});

it('el administrador registra gastos, pero anularlos es de la dueña', function (): void {
    $administrador = unUsuarioCon(Rol::Administrador);
    $this->actingAs($administrador);

    expect(GastoResource::canCreate())->toBeTrue()
        ->and($administrador->can(Permisos::anularGasto()))->toBeFalse();
});

it('el administrador NO ve reportes, facturación, marcas, cajas ni usuarios', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Administrador));

    // "No van a ver reportes, facturación, marcas ni cajas" (5-dic-2026).
    expect(ReportesPage::canAccess())->toBeFalse()
        ->and(DeclaracionIsvPage::canAccess())->toBeFalse()
        ->and(MasVendidosDeLaSemanaWidget::canView())->toBeFalse()
        ->and(CaiResource::canViewAny())->toBeFalse()
        ->and(MarcaResource::canViewAny())->toBeFalse()
        ->and(CajaResource::canViewAny())->toBeFalse()
        ->and(UserResource::canViewAny())->toBeFalse()
        ->and(TiendaResource::canViewAny())->toBeFalse()
        ->and(ClienteResource::canViewAny())->toBeFalse()
        ->and(MenuDigitalPage::canAccess())->toBeFalse();
});

it('el aviso del CAI es de la dueña: el administrador no lo ve en el escritorio', function (): void {
    $this->seed(CaiDemoSeeder::class);

    $this->actingAs(unUsuarioCon(Rol::Administrador));

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertDontSee('500 facturas');

    $this->actingAs(unUsuarioCon(Rol::Duena));

    Livewire::test(AvisosWidget::class)
        ->assertOk()
        ->assertSee('500 facturas');
});

it('en el súper las marcas no aparecen, ni para la dueña', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Duena));

    expect(MarcaResource::canAccess())->toBeTrue()
        ->and(MarcaResource::shouldRegisterNavigation())->toBeTrue();

    // "Marcas no es necesario para el súper, no se muestra" (5-dic-2026).
    config(['pos.negocio' => 'abarroteria']);

    expect(MarcaResource::canAccess())->toBeFalse()
        ->and(MarcaResource::shouldRegisterNavigation())->toBeFalse();
});

it('la bitácora es de la dueña: ni el administrador ni la cajera la ven', function (): void {
    /*
     * 5-dic-2026: la policy de Activity no estaba registrada (el modelo es de
     * Spatie y Laravel no la descubre solo) y "Registros de actividad"
     * aparecía en el menú de la cajera, con los cambios de precio adentro.
     */
    $this->actingAs(unUsuarioCon(Rol::Cajera));
    expect(ActivityLogResource::canViewAny())->toBeFalse();

    $this->actingAs(unUsuarioCon(Rol::Administrador));
    expect(ActivityLogResource::canViewAny())->toBeFalse();

    $this->actingAs(unUsuarioCon(Rol::Duena));
    expect(ActivityLogResource::canViewAny())->toBeTrue();
});

it('la cajera tampoco ve marcas ni cajas', function (): void {
    $this->actingAs(unUsuarioCon(Rol::Cajera));

    expect(MarcaResource::canViewAny())->toBeFalse()
        ->and(CajaResource::canViewAny())->toBeFalse()
        ->and(MasVendidosDeLaSemanaWidget::canView())->toBeFalse();
});

// ── La dueña ──────────────────────────────────────────────────────────────

it('la cajera ve los créditos y recibe abonos, pero no los anula (5-dic-2026)', function (): void {
    $cajera = unUsuarioCon(Rol::Cajera);

    expect($cajera->can(Permisos::verCredito()))->toBeTrue()
        ->and($cajera->can(Permisos::abonarCredito()))->toBeTrue()
        ->and($cajera->can(Permisos::anularAbono()))->toBeFalse();

    $this->actingAs($cajera);
    expect(CreditoResource::canViewAny())->toBeTrue();
});

it('el administrador y la dueña anulan abonos (5-dic-2026)', function (): void {
    expect(unUsuarioCon(Rol::Administrador)->can(Permisos::anularAbono()))->toBeTrue()
        ->and(unUsuarioCon(Rol::Duena)->can(Permisos::anularAbono()))->toBeTrue();
});

it('un usuario sin rol no ve los créditos', function (): void {
    $this->actingAs(User::factory()->create());

    expect(CreditoResource::canViewAny())->toBeFalse();
});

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

it('la dueña y la cajera gestionan proveedores pero no los borran', function (): void {
    $duena = unUsuarioCon(Rol::Duena);
    $this->actingAs($duena);

    expect(ProveedorResource::canViewAny())->toBeTrue()
        ->and(ProveedorResource::canCreate())->toBeTrue()
        ->and($duena->can(Permisos::clave('update', 'Proveedor')))->toBeTrue()
        // Un proveedor con compras deja entradas apuntando a él: se desactiva.
        ->and($duena->can(Permisos::clave('delete', 'Proveedor')))->toBeFalse();

    // 5-dic-2026: la cajera lleva todo el inventario.
    $cajera = unUsuarioCon(Rol::Cajera);
    $this->actingAs($cajera);

    expect(ProveedorResource::canViewAny())->toBeTrue()
        ->and($cajera->can(Permisos::clave('delete', 'Proveedor')))->toBeFalse();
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

    expect(Role::where('name', Rol::Cajera->value)->count())->toBe(1)
        ->and(Role::where('name', Rol::Administrador->value)->count())->toBe(1);
});

it('no revienta si Shield todavía no generó un permiso', function (): void {
    Permission::query()->where('name', Permisos::dePagina(ReportesPage::class))->delete();

    // Avisa cuál falta en vez de tirar una excepción de Spatie que no dice
    // nada. Que el rol quede incompleto es mejor que un seed que no corre.
    $this->seed(RolesDeCafeteriaSeeder::class);

    expect(unUsuarioCon(Rol::Duena)->can(Permisos::dePagina(DeclaracionIsvPage::class)))->toBeTrue();
});

// ── La dueña y los usuarios (14-dic-2026) ─────────────────────────────────
// "Sindy es la dueña, debería poder ver todos excepto el mío": ve y edita a
// todos, también a los que creó Olympo, pero nunca a Soporte Olympo, ni
// puede darse ese rol.

it('la dueña ve y edita a todos los usuarios menos al de Soporte Olympo', function (): void {
    $soporte = User::factory()->create();
    $soporte->assignRole(rolDeSuperAdmin());
    $cajera = unUsuarioCon(Rol::Cajera);
    $duena = unUsuarioCon(Rol::Duena);

    $this->actingAs($duena);

    $visibles = UserResource::getEloquentQuery()->pluck('id')->all();

    expect($visibles)->toContain($cajera->id, $duena->id)
        ->and($visibles)->not->toContain($soporte->id)
        ->and(UserResource::canEdit($cajera))->toBeTrue()
        ->and(UserResource::canEdit($soporte))->toBeFalse()
        ->and(UserResource::canView($soporte))->toBeFalse()
        ->and(UserResource::canDelete($soporte))->toBeFalse();
});

it('la dueña no puede dar el rol de Soporte Olympo; Soporte sí', function (): void {
    $soporte = User::factory()->create();
    $soporte->assignRole(rolDeSuperAdmin());

    $this->actingAs(unUsuarioCon(Rol::Duena));
    $deLaDuena = UserForm::rolesQuePuedeDar(Role::query())->pluck('name')->all();

    $this->actingAs($soporte);
    $deSoporte = UserForm::rolesQuePuedeDar(Role::query())->pluck('name')->all();

    expect($deLaDuena)->toContain(Rol::Duena->value, Rol::Cajera->value)
        ->and($deLaDuena)->not->toContain(rolDeSuperAdmin()->name)
        ->and($deSoporte)->toContain(rolDeSuperAdmin()->name);
});
