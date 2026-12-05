<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Rol;
use App\Filament\Pages\DeclaracionIsvPage;
use App\Filament\Pages\MenuDigitalPage;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Filament\Pages\ReportesPage;
use App\Filament\Widgets\AvisosWidget;
use App\Filament\Widgets\MasVendidosDeLaSemanaWidget;
use App\Filament\Widgets\VentasDelDiaWidget;
use App\Support\Permisos;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Los roles del negocio y qué puede tocar cada uno (§9.G): dueña,
 * administrador (5-dic-2026, supermercado) y cajera.
 *
 *     php artisan shield:generate --all --panel=admin
 *     php artisan db:seed --class=RolesDeCafeteriaSeeder
 *
 * El orden importa: Shield tiene que haber generado los permisos y las
 * políticas ANTES, o este seeder no encuentra qué asignar.
 *
 * ── La línea que separa a los dos ────────────────────────────────────────
 * La CAJERA opera: vende, cobra, imprime y cierra su turno. Ve las ventas del
 * día para responder "¿qué pasó con el ticket 47?", pero no puede anularlas.
 *
 * La DUEÑA ve el dinero desde arriba —márgenes, reportes, ISV— y toca lo que
 * tiene consecuencias fiscales: el CAI, los precios, la configuración.
 *
 * ── Lo que la cajera NO ve, y por qué ────────────────────────────────────
 *  · Reportes del menú → muestran el MARGEN. Una cajera no debería enterarse
 *    de cuánto gana la dueña por cada café por abrir una pantalla.
 *  · ISV del mes → es información fiscal del negocio, no de la operación.
 *  · CAI, tiendas, clientes, catálogo → tocar cualquiera de esos cambia lo
 *    que sale impreso o lo que se cobra. Se configuran una vez, no en turno.
 *  · Anular una venta → es por donde se roba. Queda con nombre y motivo, sí,
 *    pero que además haga falta la dueña es el punto.
 *
 * ── Los permisos NO se escriben literales ────────────────────────────────
 * Salen de App\Support\Permisos, que los arma con la misma función y la misma
 * config que Shield. Escribir 'ViewAny:Venta' a mano acá significa que el día
 * que alguien cambie el separador, los roles quedan vacíos EN SILENCIO.
 */
class RolesDeCafeteriaSeeder extends Seeder
{
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->crearRol(Rol::Cajera, $this->permisosDeCajera());
        $this->crearRol(Rol::Administrador, $this->permisosDeAdministrador());
        $this->crearRol(Rol::Duena, $this->permisosDeDuena());

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Vender y nada más. Es el rol que se le da a alguien el primer día.
     *
     * @return array<int, string>
     */
    private function permisosDeCajera(): array
    {
        return [
            // La pantalla donde pasa su día.
            Permisos::dePagina(PuntoDeVentaPage::class),

            /*
             * Ver las ventas —para responder "¿qué pasó con el ticket 47?"— y
             * reimprimir. NO anular: eso es de la dueña.
             */
            ...Permisos::soloLectura('Venta'),

            // Su propio corte de caja, para poder contar y cerrar el turno.
            ...Permisos::soloLectura('CajaSesion'),

            /*
             * El resumen del día que ya sale arriba del listado de ventas. Es
             * lo que vendió ELLA en su turno: no hay margen ni costo ahí.
             */
            Permisos::deWidget(VentasDelDiaWidget::class),

            /*
             * Los avisos también: turno sin abrir y fotos que faltan son cosas
             * que la cajera puede y debe resolver. El estado del CAI se le
             * muestra, pero cargarlo sigue siendo de la dueña.
             */
            Permisos::deWidget(AvisosWidget::class),

            /*
             * 5-dic-2026, supermercado: "administradores y cajeros registran
             * inventario". La cajera recibe el camión: registra la entrada
             * con el costo de la factura. No la anula, no ajusta existencias
             * y no ve la pantalla de existencias (margen y costo de todo).
             */
            ...Permisos::deRecurso('Entrada', ['viewAny', 'view', 'create']),

            // Fiado y abonos (5-dic-2026): la cajera fía sin límite a quien
            // da identidad o RTN, y recibe los abonos en el mostrador.
            Permisos::verCredito(),
            Permisos::abonarCredito(),

            /*
             * 5-dic-2026, súper: "que el cajero pueda registrar productos y
             * editarlos, también todo lo de inventario y catálogo". Lo mismo
             * que el administrador en catálogo e inventario.
             */
            ...Permisos::gestion('Producto'),
            ...Permisos::gestion('TipoProducto'),
            ...Permisos::gestionTotal('Categoria'),
            ...Permisos::gestionTotal('Unidad'),
            Permisos::anularEntrada(),
            ...Permisos::gestion('Proveedor'),
            ...Permisos::soloLectura('Existencia'),
            Permisos::ajustarExistencia(),
            ...Permisos::soloLectura('Lote'),
            ...Permisos::soloLectura('MovimientoInventario'),
        ];
    }

    /**
     * El encargado de la tienda (5-dic-2026). Opera todo el día a día —venta,
     * catálogo, inventario, proveedores, gastos— pero NO ve reportes, ISV,
     * CAI, cajas ni usuarios: eso es de la dueña.
     *
     * @return array<int, string>
     */
    private function permisosDeAdministrador(): array
    {
        return [
            ...$this->permisosDeCajera(),

            // Anular, devolver y cerrar el turno de otra cajera.
            Permisos::anularVenta(),
            Permisos::devolverVenta(),
            Permisos::revisarCaja(),
            ...Permisos::soloLectura('Devolucion'),

            // El catálogo: productos, categorías, presentaciones y unidades.
            ...Permisos::gestion('Producto'),
            ...Permisos::gestion('TipoProducto'),
            ...Permisos::gestionTotal('Categoria'),
            ...Permisos::gestionTotal('Unidad'),

            // El inventario completo.
            Permisos::verCredito(),
            Permisos::abonarCredito(),
            Permisos::anularAbono(),
            Permisos::anularEntrada(),
            ...Permisos::gestion('Proveedor'),
            ...Permisos::soloLectura('Existencia'),
            Permisos::ajustarExistencia(),
            ...Permisos::soloLectura('Lote'),
            ...Permisos::soloLectura('MovimientoInventario'),

            // Registra gastos; anularlos sigue siendo de la dueña.
            ...Permisos::deRecurso('Gasto', ['viewAny', 'view', 'create']),
        ];
    }

    /**
     * Todo lo de la cajera, más el dinero visto desde arriba y la
     * configuración. Lo único que no toca es la administración de roles:
     * eso es del instalador, no del negocio.
     *
     * @return array<int, string>
     */
    private function permisosDeDuena(): array
    {
        return [
            ...$this->permisosDeCajera(),

            // Anular con motivo: la acción que la cajera no tiene.
            Permisos::anularVenta(),
            // Devolver parte de una venta (4-dic-2026): saca efectivo de la caja.
            Permisos::devolverVenta(),
            // Contar el turno que se cerró solo a las 11:59 p. m. (4-dic-2026).
            Permisos::revisarCaja(),
            ...Permisos::soloLectura('Devolucion'),

            // El dinero desde arriba.
            Permisos::deWidget(MasVendidosDeLaSemanaWidget::class),
            Permisos::dePagina(ReportesPage::class),
            Permisos::dePagina(DeclaracionIsvPage::class),
            Permisos::dePagina(MenuDigitalPage::class),

            /*
             * El catálogo se gestiona pero NO se borra: un producto que ya se
             * vendió deja líneas apuntando a él. Se desactiva.
             */
            ...Permisos::gestion('Producto'),
            ...Permisos::gestion('Tienda'),
            ...Permisos::gestion('Cai'),
            ...Permisos::gestion('Cliente'),
            ...Permisos::gestion('TipoProducto'),
            ...Permisos::gestion('GrupoModificador'),

            // Estos todavía no dejaron rastro en una venta: se pueden borrar.
            ...Permisos::gestionTotal('Categoria'),
            ...Permisos::gestionTotal('Marca'),
            ...Permisos::gestionTotal('Unidad'),

            // Dar de alta a su cajera.
            ...Permisos::gestion('User'),

            // La bitácora (5-dic-2026): quién cambió qué precio y cuándo.
            ...Permisos::soloLectura('Activity'),

            /*
             * Inventario (13-oct-2026). Solo aparece en el menú de un negocio
             * que lo usa (config/pos.php), pero el permiso es de la dueña en
             * cualquier instalación: las existencias muestran COSTO (§9.E7).
             * Las entradas se crean y se anulan; no se editan ni se borran.
             */
            ...Permisos::deRecurso('Entrada', ['viewAny', 'view', 'create']),
            Permisos::anularEntrada(),
            // Proveedores (3-dic-2026): se gestionan, no se borran — un
            // proveedor con compras deja entradas apuntando a él.
            ...Permisos::gestion('Proveedor'),
            // Cajas (5-dic-2026): la dueña agrega Caja 2, Caja 3… No se borran.
            ...Permisos::gestion('Caja'),
            ...Permisos::soloLectura('Existencia'),
            Permisos::ajustarExistencia(),
            // Vencimientos (4-dic-2026): se ven y se dan de baja con el
            // permiso de ajustar; los lotes nacen de las entradas.
            ...Permisos::soloLectura('Lote'),
            ...Permisos::soloLectura('MovimientoInventario'),

            // Gastos: se registran y se anulan con motivo, como todo dinero.
            ...Permisos::deRecurso('Gasto', ['viewAny', 'view', 'create']),
            Permisos::verCredito(),
            Permisos::abonarCredito(),
            Permisos::anularAbono(),
            Permisos::anularGasto(),
        ];
    }

    /**
     * @param array<int, string> $permisos
     */
    private function crearRol(Rol $rol, array $permisos): void
    {
        $modelo = Role::firstOrCreate(['name' => $rol->value], ['guard_name' => 'web']);

        /*
         * Se asignan solo los permisos que EXISTEN. Uno inventado haría
         * reventar el seeder con un mensaje de Spatie que no dice cuál falta;
         * así, si Shield todavía no generó algo, el rol queda sin esa pieza y
         * el aviso de abajo dice exactamente cuál.
         */
        $existentes = Permission::query()
            ->whereIn('name', array_values(array_unique($permisos)))
            ->pluck('name');

        $faltantes = array_diff(array_unique($permisos), $existentes->all());

        $modelo->syncPermissions($existentes->all());

        $this->command?->info("✓ {$rol->etiqueta()}: {$existentes->count()} permisos");

        if ($faltantes !== []) {
            $this->command?->warn(
                '  ⚠️  Sin generar todavía: '.implode(', ', $faltantes).
                '  → corré php artisan shield:generate --all --panel=admin'
            );
        }
    }
}
