<?php

declare(strict_types=1);

use App\Models\Categoria;
use App\Models\Imagen;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Services\Catalogo\GuardarImagenesService;
use Database\Seeders\PerfilCafeteriaSeeder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
|--------------------------------------------------------------------------
| IMÁGENES DEL CATÁLOGO
|--------------------------------------------------------------------------
| El menú digital vive de las fotos (§9.G.7). Estos tests protegen dos cosas
| que se rompen en silencio: que una foto reemplazada deje su archivo huérfano
| ocupando disco, y que dos filas queden marcadas como principal — lo cual el
| índice único parcial de Postgres rechaza y tumba el guardado entero.
*/

function servicioImagenes(): GuardarImagenesService
{
    return app(GuardarImagenesService::class);
}

function productoConFotos(string $nombre = 'Producto con fotos'): Producto
{
    return Producto::create([
        'tipo_producto_id' => TipoProducto::where('slug', 'reposteria')->firstOrFail()->id,
        'categoria_id'     => Categoria::firstOrFail()->id,
        'unidad_id'        => Unidad::firstOrFail()->id,
        'nombre'           => $nombre,
        'slug'             => Str::slug($nombre),
        'activo'           => true,
    ]);
}

beforeEach(function (): void {
    Storage::fake('public');
    $this->seed(PerfilCafeteriaSeeder::class);
});

it('guarda las imágenes en orden y marca la primera como principal', function (): void {
    $producto = productoConFotos();

    servicioImagenes()->sincronizar($producto, [
        'productos/uno.webp',
        'productos/dos.webp',
        'productos/tres.webp',
    ], 'Croissant');

    $imagenes = $producto->imagenes()->orderBy('orden')->get();

    expect($imagenes)->toHaveCount(3)
        ->and($imagenes->pluck('ruta')->all())->toBe([
            'productos/uno.webp', 'productos/dos.webp', 'productos/tres.webp',
        ])
        ->and($imagenes->first()->es_principal)->toBeTrue()
        ->and($imagenes->where('es_principal', true))->toHaveCount(1)
        ->and($imagenes->first()->alt)->toBe('Croissant');
});

it('nunca deja dos imágenes principales al reordenar', function (): void {
    $producto = productoConFotos();

    servicioImagenes()->sincronizar($producto, ['productos/a.webp', 'productos/b.webp']);

    // Reordenar es el caso que revienta el índice único parcial si se marca la
    // nueva principal antes de apagar la vieja.
    servicioImagenes()->sincronizar($producto, ['productos/b.webp', 'productos/a.webp']);

    $imagenes = $producto->imagenes()->orderBy('orden')->get();

    expect($imagenes->where('es_principal', true))->toHaveCount(1)
        ->and($imagenes->first()->ruta)->toBe('productos/b.webp')
        ->and($imagenes->first()->es_principal)->toBeTrue();
});

it('borra del disco el archivo de una imagen quitada', function (): void {
    $producto = productoConFotos();

    Storage::disk('public')->put('productos/vieja.webp', 'contenido');
    Storage::disk('public')->put('productos/nueva.webp', 'contenido');

    servicioImagenes()->sincronizar($producto, ['productos/vieja.webp']);
    servicioImagenes()->sincronizar($producto, ['productos/nueva.webp']);

    // Sin esto el WebP se queda ocupando disco para siempre (Apéndice C).
    Storage::disk('public')->assertMissing('productos/vieja.webp');
    Storage::disk('public')->assertExists('productos/nueva.webp');

    expect($producto->imagenes()->count())->toBe(1);
});

it('es idempotente: sincronizar dos veces lo mismo no duplica filas', function (): void {
    $producto = productoConFotos();

    servicioImagenes()->sincronizar($producto, ['productos/x.webp']);
    servicioImagenes()->sincronizar($producto, ['productos/x.webp']);

    expect(Imagen::query()->count())->toBe(1);
});

it('deja el producto sin imágenes cuando la lista llega vacía', function (): void {
    $producto = productoConFotos();

    servicioImagenes()->sincronizar($producto, ['productos/y.webp']);
    servicioImagenes()->sincronizar($producto, []);

    expect($producto->imagenes()->count())->toBe(0);
});

it('devuelve las rutas en el orden guardado', function (): void {
    $producto = productoConFotos();

    $rutas = ['productos/1.webp', 'productos/2.webp', 'productos/3.webp'];
    servicioImagenes()->sincronizar($producto, $rutas);

    expect(servicioImagenes()->rutasDe($producto))->toBe($rutas);
});
