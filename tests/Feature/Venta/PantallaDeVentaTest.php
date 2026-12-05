<?php

declare(strict_types=1);

use App\Enums\EstadoCajaSesion;
use App\Enums\FormaPago;
use App\Filament\Pages\PuntoDeVentaPage;
use App\Models\CajaSesion;
use App\Models\Carrito;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\CodigoBarra;
use App\Models\GrupoModificador;
use App\Models\Modificador;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Models\Venta;
use App\Services\Caja\CerrarCajaService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
|--------------------------------------------------------------------------
| PANTALLA DE VENTA (§14 · §16)
|--------------------------------------------------------------------------
| Los tests del motor (CobrarVentaTest) prueban que el dinero cuadre. Estos
| prueban lo otro: que la cajera pueda LLEGAR a cobrarlo. Un total correcto
| que nadie puede armar en el mostrador no sirve de nada.
|
| Se prueba el comportamiento, no la maquinaria: se toca lo mismo que toca un
| dedo en la tablet — elegirProducto, agregar, alternarModificador, cobrar.
*/

/**
 * Un producto con varias presentaciones: es el caso que abre el selector.
 *
 * @param array<int, string> $precios
 */
function unProductoConTamanos(array $precios = ['45.00', '55.00', '65.00']): Producto
{
    $producto = Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'bebida-caliente')->firstOrFail()->id,
        'categoria_id'     => Categoria::firstOrFail()->id,
        'unidad_id'        => Unidad::firstOrFail()->id,
        'nombre'           => 'Capuchino',
        'slug'             => 'capuchino-'.Str::random(6),
        'activo'           => true,
    ]);

    foreach ($precios as $i => $precio) {
        Variante::create([
            'producto_id'         => $producto->id,
            'sku'                 => Str::upper(Str::random(8)),
            'clave_atributos'     => (string) $i,
            'nombre_variante'     => ['8 oz', '12 oz', '16 oz'][$i] ?? "T{$i}",
            'precio_venta'        => $precio,
            'costo'               => '12.0000',
            'tasa_isv'            => '0.1500',
            'controla_existencia' => false,
            'activo'              => true,
        ]);
    }

    return $producto->refresh();
}

/**
 * @return Testable<PuntoDeVentaPage>
 */
function laPantalla(): Testable
{
    return Livewire::test(PuntoDeVentaPage::class);
}

/**
 * La instancia REAL de la página detrás del componente de prueba.
 *
 * `Testable::instance()` devuelve un Component genérico, así que todo lo que
 * se le pida sale como `mixed` y PHPStan no puede verificar nada de lo que
 * devuelven catalogo(), precioDeLinea() o totales(). Tiparlo acá una sola vez
 * es lo que hace que esas firmas cuenten en los tests.
 *
 * @param Testable<PuntoDeVentaPage> $pantalla
 */
function laPagina(Testable $pantalla): PuntoDeVentaPage
{
    /** @var PuntoDeVentaPage $pagina */
    $pagina = $pantalla->instance();

    return $pagina;
}

beforeEach(function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    Filament::setCurrentPanel('admin');

    $this->actingAs(elCajero());
});

// ── Caja ──────────────────────────────────────────────────────────────────

it('avisa en la caja cuando el turno viene de un día anterior, sin trabar la venta', function (): void {
    $sesion = turnoAbierto();
    $sesion->update(['fecha_operacion' => Carbon::today()->subDay()->toDateString()]);

    laPantalla()
        ->assertOk()
        ->assertSee('abierto desde el')
        ->assertSee('cerralo al terminar el día');
});

it('con el turno de hoy no avisa nada', function (): void {
    turnoAbierto();

    laPantalla()
        ->assertOk()
        ->assertDontSee('cerralo al terminar el día');
});

it('sin turno abierto no hay carrito que cobrar', function (): void {
    $variante = unaVariante();

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        // Se puede armar el carrito, pero el cobro no se abre: sin caja no se
        // cobra (§8.4), y el estado vacío guía a abrirla.
        ->assertSet('cobrando', false);
});

it('abre la caja con el fondo que se digita', function (): void {
    laPantalla()
        ->set('montoApertura', '750.00')
        ->call('abrirCaja')
        ->assertSet('cierre', []);

    expect(CajaSesion::query()->count())->toBe(1)
        ->and((string) CajaSesion::query()->firstOrFail()->monto_apertura)->toBe('750.00');
});

it('no abre la caja sin escribir el fondo, y acepta lo que se copia del conteo (5-dic-2026)', function (): void {
    laPantalla()
        ->assertSet('montoApertura', '')
        ->call('abrirCaja')
        ->assertHasErrors(['montoApertura' => 'required'])
        ->set('montoApertura', 'quinientos')
        ->call('abrirCaja')
        ->assertHasErrors(['montoApertura' => 'regex'])
        ->set('montoApertura', '-5')
        ->call('abrirCaja')
        ->assertHasErrors(['montoApertura' => 'regex']);

    expect(CajaSesion::query()->count())->toBe(0);

    laPantalla()
        ->set('montoApertura', 'L 1,250.5')
        ->call('abrirCaja')
        ->assertHasNoErrors()
        ->assertSet('montoApertura', '');

    expect((string) CajaSesion::query()->firstOrFail()->monto_apertura)->toBe('1250.50');
});

it('cero vale si se escribe', function (): void {
    laPantalla()->set('montoApertura', '0')->call('abrirCaja')->assertHasNoErrors();

    expect((string) CajaSesion::query()->firstOrFail()->monto_apertura)->toBe('0.00');
});

// ── Cuadrícula del menú ───────────────────────────────────────────────────

it('muestra el menú completo agrupado por categoría sin buscar nada', function (): void {
    turnoAbierto();
    unaVariante();

    $catalogo = laPagina(laPantalla())->catalogo();

    expect($catalogo)->not->toBeEmpty()
        ->and($catalogo[0])->toHaveKeys(['nombre', 'productos'])
        ->and($catalogo[0]['productos'][0])->toHaveKeys(['id', 'nombre', 'imagen', 'desde', 'variantes']);
});

it('el buscador RECORTA la cuadrícula en vez de reemplazarla', function (): void {
    turnoAbierto();
    unaVariante();                    // "Latte xxxx"
    unProductoConTamanos();           // "Capuchino"

    $pantalla = laPantalla()->call('filtrar', 'capuchino');

    $nombres = collect(laPagina($pantalla)->catalogo())
        ->pluck('productos')
        ->flatten(1)
        ->pluck('nombre');

    expect($nombres)->toContain('Capuchino')
        ->and($nombres->filter(fn (string $n): bool => str_starts_with($n, 'Latte')))->toBeEmpty();
});

it('el filtro también pega contra el nombre de la categoría', function (): void {
    turnoAbierto();
    unaVariante();

    $categoria = Categoria::firstOrFail();

    $pantalla = laPantalla()->call('filtrar', $categoria->nombre);

    expect(laPagina($pantalla)->catalogo())->not->toBeEmpty();
});

it('un filtro sin coincidencias deja la cuadrícula vacía, no el menú entero', function (): void {
    turnoAbierto();
    unaVariante();

    expect(laPagina(laPantalla()->call('filtrar', 'zzzz-no-existe'))->catalogo())->toBe([]);
});

// ── Agregar al carrito ────────────────────────────────────────────────────

it('tocar un producto de una sola presentación lo agrega directo', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('elegirProducto', $variante->producto_id)
        ->assertSet('eligiendo', null)
        ->assertCount('lineas', 1);
});

it('tocar un producto con varias presentaciones pregunta antes de agregar', function (): void {
    turnoAbierto();
    $producto = unProductoConTamanos();

    laPantalla()
        ->call('elegirProducto', $producto->id)
        // Nada en el carrito todavía: primero hay que elegir el tamaño.
        ->assertCount('lineas', 0)
        ->assertSet('eligiendo', $producto->id);
});

it('el segundo toque del mismo producto sube la cantidad, no duplica el renglón', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('agregar', $variante->id)
        ->assertCount('lineas', 1);

    expect($pantalla->get('lineas')[0]['cantidad'])->toBe('2.000');
});

it('el lector de códigos agrega sin pedir confirmación', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $codigo = CodigoBarra::create([
        'variante_id'  => $variante->id,
        'codigo'       => '7501234567890',
        'es_principal' => true,
    ]);

    laPantalla()
        ->call('buscar', $codigo->codigo)
        ->assertCount('lineas', 1)
        // Y el buscador queda limpio, listo para el siguiente disparo.
        ->assertSet('busqueda', '');
});

it('Enter con un solo resultado de una sola presentación lo agrega', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('buscar', $variante->producto->nombre)
        ->assertCount('lineas', 1);
});

it('Enter con un solo resultado de varias presentaciones abre el selector', function (): void {
    turnoAbierto();
    $producto = unProductoConTamanos();

    laPantalla()
        ->call('buscar', 'Capuchino')
        ->assertCount('lineas', 0)
        ->assertSet('eligiendo', $producto->id);
});

it('quitar y vaciar dejan el carrito como estaba', function (): void {
    turnoAbierto();
    $variante = unaVariante();

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('quitar', 0)
        ->assertCount('lineas', 0);

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('vaciar')
        ->assertCount('lineas', 0);
});

// ── Modificadores (D5) ────────────────────────────────────────────────────

it('ofrece los extras que cuelgan del TIPO de producto, no del producto', function (): void {
    turnoAbierto();
    $variante = unaVariante();

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0);

    $grupos = collect(laPagina($pantalla)->gruposDeLinea())->pluck('nombre');

    // El seeder engancha estos tres a `bebida-caliente`. El producto se creó
    // recién y no configuró nada: los hereda del tipo.
    expect($grupos)->toContain('Tipo de leche', 'Extras', 'Preparación');
});

it('un grupo de max 1 se comporta como radio: la nueva reemplaza a la anterior', function (): void {
    turnoAbierto();
    $variante = unaVariante();

    $leche = GrupoModificador::where('slug', 'tipo-de-leche')->firstOrFail();
    $almendra = $leche->modificadores()->where('nombre', 'Almendra')->firstOrFail();
    $avena = $leche->modificadores()->where('nombre', 'Avena')->firstOrFail();

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0)
        ->call('alternarModificador', $leche->id, $almendra->id)
        ->call('alternarModificador', $leche->id, $avena->id);

    expect($pantalla->get('seleccionMods')[$leche->id])->toBe([$avena->id])
        ->and($pantalla->get('errorMods'))->toBe('');
});

it('un grupo múltiple acumula varias opciones a la vez', function (): void {
    turnoAbierto();
    $variante = unaVariante();

    $preparacion = GrupoModificador::where('slug', 'preparacion')->firstOrFail();
    $opciones = $preparacion->modificadores()->get();

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0);

    foreach ($opciones as $opcion) {
        $pantalla->call('alternarModificador', $preparacion->id, $opcion->id);
    }

    // El seeder deja max = 4 y hay exactamente 4 opciones: entran todas.
    expect($pantalla->get('seleccionMods')[$preparacion->id])->toHaveCount(4)
        ->and($pantalla->get('errorMods'))->toBe('');
});

it('avisa cuando se pasa del máximo del grupo, sin marcar de más', function (): void {
    turnoAbierto();
    $variante = unaVariante();

    $preparacion = GrupoModificador::where('slug', 'preparacion')->firstOrFail();

    // El seeder deja max = 4 con exactamente 4 opciones. Una quinta es la que
    // hace tocar el techo — y el techo lo decide el SERVIDOR, no la vista.
    $quinta = Modificador::create([
        'grupo_modificador_id' => $preparacion->id,
        'nombre'               => 'Doble vaso',
        'precio_extra'         => '0.00',
        'orden'                => 99,
        'activo'               => true,
    ]);

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0);

    foreach ($preparacion->modificadores()->where('id', '!=', $quinta->id)->get() as $opcion) {
        $pantalla->call('alternarModificador', $preparacion->id, $opcion->id);
    }

    $pantalla->call('alternarModificador', $preparacion->id, $quinta->id);

    expect($pantalla->get('seleccionMods')[$preparacion->id])->toHaveCount(4)
        ->and($pantalla->get('seleccionMods')[$preparacion->id])->not->toContain($quinta->id)
        ->and($pantalla->get('errorMods'))->toContain('hasta 4');
});

it('el extra sube el precio unitario y el total de la venta', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $leche = GrupoModificador::where('slug', 'tipo-de-leche')->firstOrFail();
    $almendra = $leche->modificadores()->where('nombre', 'Almendra')->firstOrFail(); // +20.00

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0)
        ->call('alternarModificador', $leche->id, $almendra->id);

    // El precio previsto se mueve ANTES de confirmar: es lo que la cajera lee.
    expect(laPagina($pantalla)->precioPrevisto())->toBe('75.00');

    $pantalla->call('guardarModificadores')
        ->assertSet('modificando', null);

    expect(laPagina($pantalla)->precioDeLinea(0))->toBe('75.00')
        ->and(laPagina($pantalla)->totalDeLinea(0))->toBe('75.00')
        ->and(laPagina($pantalla)->totales()['total'])->toBe('75.00');
});

it('el recargo se cobra por unidad, no por línea', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $leche = GrupoModificador::where('slug', 'tipo-de-leche')->firstOrFail();
    $almendra = $leche->modificadores()->where('nombre', 'Almendra')->firstOrFail();

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0)
        ->call('alternarModificador', $leche->id, $almendra->id)
        ->call('guardarModificadores')
        ->call('sumarCantidad', 0, 1);

    // Dos lattes con almendra pagan el recargo DOS veces: (55 + 20) × 2.
    expect(laPagina($pantalla)->totalDeLinea(0))->toBe('150.00');
});

it('el mismo café con extras y sin extras son dos renglones distintos', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $leche = GrupoModificador::where('slug', 'tipo-de-leche')->firstOrFail();
    $almendra = $leche->modificadores()->where('nombre', 'Almendra')->firstOrFail();

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0)
        ->call('alternarModificador', $leche->id, $almendra->id)
        ->call('guardarModificadores')
        // Fusionarlos cobraría el recargo de más o de menos.
        ->call('agregar', $variante->id)
        ->assertCount('lineas', 2);
});

it('cancelar el modal deja la línea exactamente como estaba', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $leche = GrupoModificador::where('slug', 'tipo-de-leche')->firstOrFail();
    $almendra = $leche->modificadores()->where('nombre', 'Almendra')->firstOrFail();

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0)
        ->call('alternarModificador', $leche->id, $almendra->id)
        ->call('cerrarModificadores');

    expect($pantalla->get('lineas')[0]['modificadores'])->toBe([])
        ->and(laPagina($pantalla)->precioDeLinea(0))->toBe('55.00');
});

it('los extras llegan congelados a la venta cobrada', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $leche = GrupoModificador::where('slug', 'tipo-de-leche')->firstOrFail();
    $almendra = $leche->modificadores()->where('nombre', 'Almendra')->firstOrFail();

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0)
        ->call('alternarModificador', $leche->id, $almendra->id)
        ->call('guardarModificadores')
        ->call('abrirCobro')
        ->set('efectivo', '75.00')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    $venta = Venta::query()->firstOrFail();
    $linea = $venta->lineas()->firstOrFail();

    expect((string) $venta->total)->toBe('75.00')
        ->and($linea->modificadores)->toHaveCount(1)
        ->and($linea->modificadores->first()->nombre)->toBe('Almendra')
        ->and((string) $linea->modificadores->first()->precio_extra)->toBe('20.00');
});

// ── Cobro ─────────────────────────────────────────────────────────────────

it('sugiere el efectivo redondeado a la decena de arriba', function (): void {
    turnoAbierto();
    $variante = unaVariante('87.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->assertSet('cobrando', true)
        // 87 → 90: nadie paga un café con billetes exactos.
        ->assertSet('efectivo', '90.00');
});

it('cobra, limpia el carrito y estrena clave de idempotencia', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    $pantalla = laPantalla()->call('agregar', $variante->id);
    $claveVieja = $pantalla->get('claveIdempotencia');

    $pantalla->call('abrirCobro')
        ->set('efectivo', '60.00')
        ->call('cobrar')
        ->assertCount('lineas', 0)
        ->assertSet('cobrando', false);

    expect($pantalla->get('claveIdempotencia'))->not->toBe($claveVieja)
        ->and(Venta::query()->count())->toBe(1);
});

it('no cobra si el pago no alcanza', function (): void {
    turnoAbierto();
    $variante = unaVariante('100.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->set('efectivo', '50.00')
        ->call('cobrar')
        // La línea sigue ahí: la venta no se perdió por un pago corto.
        ->assertCount('lineas', 1);

    expect(Venta::query()->count())->toBe(0);
});

// ── Cierre de caja (§8.4) ─────────────────────────────────────────────────

it('no cierra la caja con una venta a medio armar', function (): void {
    turnoAbierto();
    $variante = unaVariante();

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('cerrarCaja', '500.00')
        ->assertSet('cierre', []);

    // Cerrar acá borraría la venta sin dejar rastro y el faltante aparecería
    // en el arqueo sin explicación.
    expect(CajaSesion::query()->firstOrFail()->estado)->toBe(EstadoCajaSesion::Abierta);
});

it('el arqueo aparece recién DESPUÉS de contar', function (): void {
    turnoAbierto();          // fondo 500.00
    $variante = unaVariante('55.00');

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->set('efectivo', '55.00')
        ->call('cobrar');

    // Antes de contar, la pantalla no expone el esperado por ningún lado.
    expect($pantalla->get('cierre'))->toBe([]);

    $pantalla->call('cerrarCaja', '555.00');

    $cierre = $pantalla->get('cierre');

    expect($cierre['esperado'])->toBe('555.00')
        ->and($cierre['contado'])->toBe('555.00')
        ->and($cierre['diferencia'])->toBe('0.00');
});

it('marca el faltante con signo negativo', function (): void {
    turnoAbierto();

    $pantalla = laPantalla()->call('cerrarCaja', '480.00');

    expect($pantalla->get('cierre')['diferencia'])->toBe('-20.00')
        ->and($pantalla->get('sesionId'))->toBeNull();
});

it('al cobrar abre la impresión del ticket sola (5-dic-2026)', function (): void {
    turnoAbierto();
    $variante = unaVariante('80.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('cobrar')
        ->assertDispatched('imprimir-documento', url: route('venta.ticket', Venta::query()->firstOrFail()));
});

it('si la tienda apagó la impresión al cobrar, no se dispara', function (): void {
    turnoAbierto();
    laTienda()->update(['imprimir_al_cobrar' => false]);
    $variante = unaVariante('80.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('cobrar')
        ->assertNotDispatched('imprimir-documento');
});

it('escanear el mismo producto otra vez suma uno a su línea', function (): void {
    turnoAbierto();
    $variante = unaVariante('80.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('agregar', $variante->id)
        ->call('agregar', $variante->id)
        ->assertCount('lineas', 1)
        ->assertSet('lineas.0.cantidad', '3.000');
});

it('el cierre muestra cuánto debe haber, pide lo contado y no deja confirmar en blanco (5-dic-2026)', function (): void {
    turnoAbierto();

    $pantalla = laPantalla()
        ->call('abrirCierre')
        ->assertSet('cerrando', true)
        ->assertSee('Abrió con')
        ->assertSee('Debe haber en el cajón')
        ->call('confirmarCierre')
        ->assertHasErrors(['montoContado' => 'required'])
        ->assertSet('cerrando', true)
        ->set('montoContado', 'L 1,480')
        ->set('notasCierre', 'Un vuelto de 20 mal dado')
        ->call('confirmarCierre')
        ->assertHasNoErrors()
        ->assertSet('cerrando', false)
        ->assertSet('sesionId', null);

    expect($pantalla->get('cierre')['contado'])->toBe('1480.00')
        ->and(CajaSesion::query()->firstOrFail()->notas_cierre)->toContain('vuelto de 20');
});

it('con una venta a medio armar el cierre avisa y no cierra', function (): void {
    turnoAbierto();
    $variante = unaVariante();

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCierre')
        ->assertSee('Hay una venta a medio armar')
        ->set('montoContado', '500')
        ->call('confirmarCierre')
        ->assertSet('cerrando', true)
        ->assertNotified();

    expect(CajaSesion::query()->firstOrFail()->estaAbierta())->toBeTrue();
});

it('Esc cierra la pantalla de cierre sin cerrar la caja', function (): void {
    turnoAbierto();

    laPantalla()
        ->call('abrirCierre')
        ->call('escapar')
        ->assertSet('cerrando', false);

    expect(CajaSesion::query()->firstOrFail()->estaAbierta())->toBeTrue();
});

it('abrir el siguiente turno borra el arqueo del anterior', function (): void {
    turnoAbierto();

    laPantalla()
        ->call('cerrarCaja', '500.00')
        ->set('montoApertura', '500.00')
        ->call('abrirCaja')
        ->assertSet('cierre', []);
});

// ── Formas de pago ────────────────────────────────────────────────────────

it('arranca el cobro en efectivo, redondeado a la decena de arriba', function (): void {
    turnoAbierto();
    $variante = unaVariante('87.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->assertSet('formaPago', 'efectivo')
        // 87 → 90: nadie paga un café con billetes exactos.
        ->assertSet('efectivo', '90.00')
        ->assertSet('tarjeta', '')
        ->assertSet('transferencia', '');
});

it('tarjeta y transferencia se prellenan con el monto EXACTO', function (): void {
    turnoAbierto();
    $variante = unaVariante('87.00');

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro');

    // No se da vuelto sobre tarjeta ni transferencia (§8.4): cualquier cifra
    // distinta del total solo puede ser un error de tipeo.
    $pantalla->call('elegirFormaPago', 'tarjeta')
        ->assertSet('tarjeta', '87.00')
        ->assertSet('efectivo', '');

    $pantalla->call('elegirFormaPago', 'transferencia')
        ->assertSet('transferencia', '87.00')
        ->assertSet('tarjeta', '');
});

it('cambiar de forma limpia la anterior, para no cobrar el doble', function (): void {
    turnoAbierto();
    $variante = unaVariante('100.00');

    // El bug que esto evita: quedaban los dos montos cargados y la venta se
    // cobraba por el doble sin que nadie lo notara hasta el arqueo.
    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'tarjeta')
        ->call('elegirFormaPago', 'efectivo')
        ->assertSet('tarjeta', '')
        ->assertSet('efectivo', '100.00');
});

it('mixto arranca sin formas elegidas y sin montos: la cajera elige con qué paga', function (): void {
    turnoAbierto();
    $variante = unaVariante('100.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'mixto')
        ->assertSet('mixtas', [])
        ->assertSet('efectivo', '')
        ->assertSet('tarjeta', '')
        ->assertSet('sinContacto', '')
        ->assertSet('transferencia', '')
        ->assertSee('¿Con qué paga?')
        ->assertDontSee('Últimos 4 dígitos')
        ->assertDontSee('Número de transferencia');
});

it('cobra con transferencia por el monto exacto, sin referencia', function (): void {
    turnoAbierto();
    $variante = unaVariante('250.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'transferencia')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    $pago = Venta::query()->firstOrFail()->pagos()->firstOrFail();

    expect($pago->forma_pago)->toBe(FormaPago::Transferencia)
        ->and((string) $pago->monto)->toBe('250.00')
        ->and($pago->referencia)->toBeNull();
});

it('cobra sin contacto y el corte lo suma aparte del efectivo (5-dic-2026)', function (): void {
    $turno = turnoAbierto();
    $variante = unaVariante('180.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'sin_contacto')
        ->assertSet('sinContacto', '180.00')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    expect(Venta::query()->firstOrFail()->pagos()->firstOrFail()->forma_pago)->toBe(FormaPago::SinContacto);

    $cerrada = app(CerrarCajaService::class)->cerrar($turno, elCajero(), '500.00');

    expect((string) $cerrada->total_sin_contacto)->toBe('180.00')
        ->and((string) $cerrada->total_efectivo)->toBe('0.00')
        ->and((string) $cerrada->diferencia)->toBe('0.00');
});

it('cobra mixto con las formas que se eligieron, y «lo que falta» completa', function (): void {
    turnoAbierto();
    $variante = unaVariante('300.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'mixto')
        ->call('alternarMixta', 'efectivo')
        ->call('alternarMixta', 'sin_contacto')
        ->call('alternarMixta', 'transferencia')
        ->assertSet('mixtas', ['efectivo', 'sin_contacto', 'transferencia'])
        ->set('efectivo', '100.00')
        ->set('transferencia', '50.00')
        ->call('completarCon', 'sin_contacto')
        ->assertSet('sinContacto', '150.00')
        ->call('cobrar')
        ->assertCount('lineas', 0);

    $venta = Venta::query()->firstOrFail();

    expect($venta->pagos)->toHaveCount(3)
        ->and((string) $venta->total)->toBe('300.00');
});

it('quitar una forma del mixto borra su monto', function (): void {
    turnoAbierto();
    $variante = unaVariante('300.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'mixto')
        ->call('alternarMixta', 'tarjeta')
        ->set('tarjeta', '200.00')
        ->call('alternarMixta', 'tarjeta')
        ->assertSet('mixtas', [])
        ->assertSet('tarjeta', '');
});

it('ignora una forma de pago inventada', function (): void {
    turnoAbierto();
    $variante = unaVariante('80.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirFormaPago', 'cheque-al-portador')
        // El servidor decide qué formas existen, no lo que llegue del DOM.
        ->assertSet('formaPago', 'efectivo');
});

// ── El carrito sobrevive a una recarga (§8.4) ─────────────────────────────

it('guarda el carrito en el turno apenas se agrega algo', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()->call('agregar', $variante->id);

    $carrito = Carrito::query()->where('caja_sesion_id', $sesion->id)->firstOrFail();

    expect($carrito->lineas)->toHaveCount(1)
        ->and($carrito->lineas[0]['variante_id'])->toBe($variante->id);
});

it('recupera el carrito al volver a abrir la pantalla', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('sumarCantidad', 0, 1);

    // Se cayó el internet, la cajera recarga: quince productos escaneados no
    // se pueden perder.
    $devuelta = laPantalla();

    expect($devuelta->get('lineas'))->toHaveCount(1)
        ->and($devuelta->get('lineas')[0]['cantidad'])->toBe('2.000')
        ->and(laPagina($devuelta)->totales()['total'])->toBe('110.00');
});

it('el carrito guardado muere cuando la venta se cobra', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->set('efectivo', '55.00')
        ->call('cobrar');

    expect(Carrito::query()->where('caja_sesion_id', $sesion->id)->exists())->toBeFalse()
        ->and(laPantalla()->get('lineas'))->toBe([]);
});

it('vaciar borra el carrito guardado, no solo el de pantalla', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('vaciar');

    expect(Carrito::query()->where('caja_sesion_id', $sesion->id)->exists())->toBeFalse();
});

it('no revive una línea cuyo producto ya no se puede vender', function (): void {
    turnoAbierto();
    $vigente = unaVariante('55.00');
    $retirado = unaVariante('80.00');

    laPantalla()
        ->call('agregar', $vigente->id)
        ->call('agregar', $retirado->id);

    // La dueña dio de baja la variante mientras el carrito estaba guardado.
    // Cobrarla reventaría contra la clave foránea con la clienta enfrente.
    $retirado->update(['activo' => false]);

    $devuelta = laPantalla();

    expect($devuelta->get('lineas'))->toHaveCount(1)
        ->and($devuelta->get('lineas')[0]['variante_id'])->toBe($vigente->id);
});

it('el carrito es de SU turno: uno nuevo arranca vacío', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()->call('agregar', $variante->id);

    // Se cierra el turno y se abre otro: el carrito del anterior no se hereda.
    app(CerrarCajaService::class)->cerrar($sesion, elCajero(), '500.00');
    turnoAbierto();

    expect(laPantalla()->get('lineas'))->toBe([]);
});

// ── Factura con RTN y clientes (§8.5) ─────────────────────────────────────

it('vende a público general sin pedirle el RTN a nadie', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        // Apagado por defecto: la enorme mayoría de los cafés se venden así.
        ->assertSet('conRtn', false)
        ->set('efectivo', '55.00')
        ->call('cobrar');

    $venta = Venta::query()->firstOrFail();

    expect($venta->cliente_id)->toBeNull()
        ->and($venta->esNominativa())->toBeFalse();
});

it('registra al cliente la primera vez y lo congela en la venta', function (): void {
    turnoAbierto();
    $variante = unaVariante('115.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirTipoCliente', 'rtn')
        ->set('clienteNombre', 'Inversiones La Ceiba S. de R.L.')
        ->set('clienteRtn', '0801-1998-501234')
        ->set('efectivo', '115.00')
        ->call('cobrar');

    $cliente = Cliente::query()->firstOrFail();
    $venta = Venta::query()->firstOrFail();

    // El RTN se guarda en dígitos aunque se teclee con guiones: si no, la
    // próxima búsqueda no lo encuentra y se duplica el cliente.
    expect($cliente->rtn)->toBe('08011998501234')
        ->and($cliente->nombre)->toBe('Inversiones La Ceiba S. de R.L.')
        ->and($venta->cliente_id)->toBe($cliente->id)
        ->and($venta->cliente_nombre)->toBe('Inversiones La Ceiba S. de R.L.')
        ->and($venta->cliente_rtn)->toBe('08011998501234');
});

it('la segunda visita reutiliza al cliente en vez de duplicarlo', function (): void {
    $sesion = turnoAbierto();
    $variante = unaVariante('115.00');

    foreach ([1, 2] as $visita) {
        laPantalla()
            ->call('agregar', $variante->id)
            ->call('abrirCobro')
            ->call('elegirTipoCliente', 'rtn')
            ->set('clienteNombre', 'Contador Pérez')
            ->set('clienteRtn', '08011998501234')
            ->set('efectivo', '115.00')
            ->call('cobrar');
    }

    expect(Cliente::query()->count())->toBe(1)
        ->and(Venta::query()->count())->toBe(2);
});

it('encuentra al cliente guardado mientras se teclea el RTN', function (): void {
    turnoAbierto();

    $cliente = Cliente::create([
        'nombre' => 'Café del Valle S.A.',
        'rtn'    => '08019985012345',
        'activo' => true,
    ]);

    $pantalla = laPantalla()->call('buscarCliente', '0801-9985-012345');

    // Catorce dígitos ya son inequívocos: se elige solo, sin tocar la lista.
    expect($pantalla->get('clienteId'))->toBe($cliente->id)
        ->and($pantalla->get('clienteNombre'))->toBe('Café del Valle S.A.');
});

it('también busca por nombre, para no dictar catorce dígitos', function (): void {
    turnoAbierto();

    Cliente::create(['nombre' => 'Ferretería El Martillo', 'rtn' => '08011998501234', 'activo' => true]);

    $pantalla = laPantalla()->call('buscarCliente', 'martillo');

    expect($pantalla->get('clientesSugeridos'))->toHaveCount(1)
        ->and($pantalla->get('clientesSugeridos')[0]['nombre'])->toBe('Ferretería El Martillo');
});

it('se niega a cobrar con un RTN incompleto, antes de tocar el dinero', function (): void {
    turnoAbierto();
    $variante = unaVariante('115.00');

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirTipoCliente', 'rtn')
        ->set('clienteNombre', 'Alguien')
        ->set('clienteRtn', '0801199')
        ->set('efectivo', '115.00')
        ->call('cobrar');

    /*
     * Corregirlo después de cobrar significa anular y volver a emitir, y
     * quemar un número de factura por un dedazo.
     */
    expect(Venta::query()->count())->toBe(0)
        ->and($pantalla->get('errorCliente'))->toContain('14 dígitos')
        ->and($pantalla->get('lineas'))->toHaveCount(1);
});

it('exige el nombre: es lo que va impreso en la factura', function (): void {
    turnoAbierto();
    $variante = unaVariante('115.00');

    $pantalla = laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirTipoCliente', 'rtn')
        ->set('clienteRtn', '08011998501234')
        ->set('efectivo', '115.00')
        ->call('cobrar');

    expect(Venta::query()->count())->toBe(0)
        ->and($pantalla->get('errorCliente'))->toContain('nombre');
});

it('un nombre suelto se imprime pero NO ensucia la tabla de clientes', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('elegirTipoCliente', 'rtn')
        ->set('clienteNombre', 'Juan')
        ->set('efectivo', '55.00')
        ->call('cobrar');

    // Llenar la tabla de "Juan" sueltos la vuelve inútil para buscar.
    expect(Cliente::query()->count())->toBe(0)
        ->and(Venta::query()->firstOrFail()->cliente_id)->toBeNull();
});

it('el cobro arranca en consumidor final: nadie tiene que pedir nada', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        // Es la respuesta del 95 % de la gente: no debería costar ni un toque.
        ->assertSet('tipoCliente', 'final')
        ->assertSet('conRtn', false);
});

it('elegir con RTN y volver a consumidor final borra lo tecleado', function (): void {
    turnoAbierto();

    laPantalla()
        ->call('elegirTipoCliente', 'rtn')
        ->set('clienteNombre', 'Alguien S.A.')
        ->set('clienteRtn', '08011998501234')
        ->call('elegirTipoCliente', 'final')
        ->assertSet('conRtn', false)
        ->assertSet('clienteNombre', '')
        ->assertSet('clienteRtn', '');
});

it('ignora un tipo de cliente inventado', function (): void {
    turnoAbierto();

    laPantalla()
        ->call('elegirTipoCliente', 'a-nombre-del-vecino')
        ->assertSet('tipoCliente', 'final');
});

it('abrir el cobro cierra lo que hubiera quedado abierto detrás', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    /*
     * El modal tapa la pantalla entera. Dejar el selector de extras abierto
     * detrás significa volver a encontrarlo al cancelar el cobro, sin saber
     * por qué apareció.
     */
    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirModificadores', 0)
        ->call('abrirCobro')
        ->assertSet('modificando', null)
        ->assertSet('cobrando', true);
});

it('Escape cierra los extras antes que el cobro', function (): void {
    turnoAbierto();
    $variante = unaVariante('55.00');

    laPantalla()
        ->call('agregar', $variante->id)
        ->call('abrirCobro')
        ->call('abrirModificadores', 0)
        ->call('escapar')
        ->assertSet('modificando', null)
        // Escape cierra de adentro hacia afuera: el cobro sigue abierto.
        ->assertSet('cobrando', true);
});
