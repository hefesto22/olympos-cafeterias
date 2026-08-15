<?php

declare(strict_types=1);

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\GenerarQrService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| VITRINA PÚBLICA — §9.G
|--------------------------------------------------------------------------
| El catálogo es el ÚNICO punto expuesto a internet abierto. §9.G.2 exige un
| TEST DE FUGA en la Definition of Done: se golpea la ruta pública y se
| verifica que el costo y la existencia no aparecen en el HTML.
|
| Este archivo es esa red. Si alguien mañana cambia el servicio para devolver
| modelos Eloquent en vez de arreglos, estos tests se ponen rojos antes de
| que el costo de cada producto llegue a Google.
*/

function tiendaPublica(): Tienda
{
    return Tienda::query()->firstOrFail();
}

/**
 * Producto publicado con un costo imposible de confundir con otra cosa.
 */
function productoPublicado(string $nombre, string $precio, string $costo): Producto
{
    $producto = Producto::create([
        'tipo_producto_id'     => TipoProducto::where('slug', 'reposteria')->firstOrFail()->id,
        'categoria_id'         => Categoria::where('slug', 'reposteria')->firstOrFail()->id,
        'unidad_id'            => Unidad::firstOrFail()->id,
        'nombre'               => $nombre,
        'slug'                 => Str::slug($nombre),
        'descripcion'          => 'Descripción visible en el menú.',
        'activo'               => true,
        'publicar_en_catalogo' => true,
    ]);

    Variante::create([
        'producto_id'         => $producto->id,
        'sku'                 => Str::upper(Str::slug($nombre)),
        'clave_atributos'     => '',
        'precio_venta'        => $precio,
        'costo'               => $costo,
        'tasa_isv'            => '0.1500',
        'controla_existencia' => false,
        'activo'              => true,
    ]);

    return $producto;
}

beforeEach(function (): void {
    // @vite reventaría sin manifest compilado; el test no evalúa los assets.
    $this->withoutVite();
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);
});

it('muestra el menú de una tienda con el catálogo encendido', function (): void {
    productoPublicado('Pan de banano', '55.00', '17.0000');

    $this->get(route('catalogo.menu', tiendaPublica()))
        ->assertOk()
        ->assertSee('Pan de banano')
        ->assertSee('L 55.00')
        ->assertSee('Descripción visible en el menú.');
});

it('NO filtra el costo ni la existencia al HTML público (§9.G.2)', function (): void {
    // Un costo que no puede aparecer por casualidad en ninguna otra parte.
    productoPublicado('Torta de chocolate', '120.00', '37.7777');

    $html = (string) $this->get(route('catalogo.menu', tiendaPublica()))->assertOk()->getContent();

    /*
     * Una aserción por línea, sin encadenar varios ->not.
     * Encadenados, después del primero la expectativa vuelve a
     * Expectation<mixed> y PHPStan nivel 7 ya no resuelve la propiedad.
     * Separadas también se lee mejor cuál falló.
     */
    expect($html)->not->toContain('37.7777');            // el costo exacto
    expect($html)->not->toContain('37.78');              // el costo redondeado
    expect($html)->not->toContain('costo');              // el nombre del campo
    expect($html)->not->toContain('costo_promedio');
    expect($html)->not->toContain('existencia');
    expect($html)->not->toContain('controla_existencia');

    // El precio SÍ va: es lo que la clienta paga y lo que debe decir el menú.
    expect($html)->toContain('120.00');
});

it('no publica productos con publicar_en_catalogo en false (§9.G.4)', function (): void {
    productoPublicado('Producto secreto', '99.00', '10.0000')
        ->update(['publicar_en_catalogo' => false]);

    $this->get(route('catalogo.menu', tiendaPublica()))
        ->assertOk()
        ->assertDontSee('Producto secreto');
});

it('no publica productos inactivos', function (): void {
    productoPublicado('Producto descontinuado', '99.00', '10.0000')
        ->update(['activo' => false]);

    $this->get(route('catalogo.menu', tiendaPublica()))
        ->assertOk()
        ->assertDontSee('Producto descontinuado');
});

it('devuelve 404 si la tienda tiene el catálogo apagado', function (): void {
    $tienda = tiendaPublica();
    $tienda->update(['catalogo_activo' => false]);

    // 404 y no una página vacía: no confirmamos que el slug existe.
    $this->get(route('catalogo.menu', $tienda))->assertNotFound();
});

it('devuelve 404 si la tienda está inactiva', function (): void {
    $tienda = tiendaPublica();
    $tienda->update(['activa' => false]);

    $this->get(route('catalogo.menu', $tienda))->assertNotFound();
});

it('mantiene el menú fuera de los buscadores por defecto (§9.G.10)', function (): void {
    productoPublicado('Café del día', '30.00', '9.0000');

    $this->get(route('catalogo.menu', tiendaPublica()))
        ->assertOk()
        ->assertSee('noindex', false);

    $this->get('/robots.txt')
        ->assertOk()
        ->assertSee('Disallow: /')
        ->assertDontSee('Allow:');
});

it('permite indexar solo la tienda que la dueña marcó', function (): void {
    $tienda = tiendaPublica();
    $tienda->update(['indexable' => true]);

    $this->get('/robots.txt')
        ->assertOk()
        ->assertSee("Allow: /catalogo/{$tienda->slug}");

    $this->get(route('catalogo.menu', $tienda))
        ->assertOk()
        ->assertDontSee('noindex', false);
});

it('refresca el menú cuando cambia un precio (§9.G.6)', function (): void {
    $producto = productoPublicado('Capuchino', '50.00', '15.0000');

    $this->get(route('catalogo.menu', tiendaPublica()))->assertSee('L 50.00');

    $producto->variantes()->first()->update(['precio_venta' => '58.00']);

    // Sin invalidación por evento, acá seguiría diciendo 50.00 hasta que
    // venciera el TTL — y eso es un reclamo en el mostrador.
    $this->get(route('catalogo.menu', tiendaPublica()))
        ->assertSee('L 58.00')
        ->assertDontSee('L 50.00');
});

/*
|--------------------------------------------------------------------------
| QR IMPRIMIBLE (§9.G.9)
|--------------------------------------------------------------------------
*/

it('genera el QR del menú como SVG vectorial', function (): void {
    $svg = app(GenerarQrService::class)
        ->svg('https://ejemplo.test/catalogo/prueba');

    // SVG y no PNG: este QR termina impreso y pegado en una puerta. Un PNG se
    // pixela al ampliarlo, y un QR pixelado no se lee a la primera.
    expect($svg)->toContain('<svg');
    expect($svg)->toContain('viewBox');
    // Sin la declaración XML, que rompe la validación al incrustarlo en HTML.
    expect($svg)->not->toStartWith('<?xml');
});

it('la hoja imprimible del QR exige estar autenticado', function (): void {
    // No es parte de la vitrina: la genera la dueña desde el panel.
    $this->get(route('catalogo.qr', tiendaPublica()))->assertRedirect();
});

it('muestra la hoja imprimible con el enlace en texto como respaldo', function (): void {
    $this->actingAs(User::factory()->create());

    $tienda = tiendaPublica();

    $this->get(route('catalogo.qr', $tienda))
        ->assertOk()
        ->assertSee($tienda->nombre)
        ->assertSee('Escaneá para ver el menú')
        // Si la cámara falla, el enlace tiene que poder teclearse.
        ->assertSee(route('catalogo.menu', $tienda))
        ->assertSee('<svg', false);
});
