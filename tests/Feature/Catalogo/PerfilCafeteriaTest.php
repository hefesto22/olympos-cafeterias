<?php

declare(strict_types=1);

use App\Models\Atributo;
use App\Models\Categoria;
use App\Models\GrupoModificador;
use App\Models\Modificador;
use App\Models\Tienda;
use App\Models\TipoProducto;
use Database\Seeders\PerfilCafeteriaSeeder;
use Database\Seeders\TiendaSeeder;

/*
|--------------------------------------------------------------------------
| PERFIL DE CAFETERÍA
|--------------------------------------------------------------------------
| Estos tests protegen la tesis del producto (§1.1): instalar un rubro tiene
| que ser un seeder, y ese seeder tiene que poder correrse dos veces y
| convivir con los perfiles de otros rubros sin pisarlos.
*/

it('siembra el andamio completo del rubro', function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    expect(TipoProducto::count())->toBe(5)
        ->and(TipoProducto::where('slug', 'bebida-caliente')->exists())->toBeTrue()
        ->and(Categoria::whereNull('parent_id')->count())->toBe(3)
        ->and(GrupoModificador::count())->toBe(3)
        ->and(Modificador::count())->toBe(14);
});

it('es idempotente: correrlo dos veces no duplica nada', function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    $antes = [
        'tipos'         => TipoProducto::count(),
        'categorias'    => Categoria::count(),
        'atributos'     => Atributo::count(),
        'grupos'        => GrupoModificador::count(),
        'modificadores' => Modificador::count(),
    ];

    $this->seed(PerfilCafeteriaSeeder::class);

    expect(TipoProducto::count())->toBe($antes['tipos'])
        ->and(Categoria::count())->toBe($antes['categorias'])
        ->and(Atributo::count())->toBe($antes['atributos'])
        ->and(GrupoModificador::count())->toBe($antes['grupos'])
        ->and(Modificador::count())->toBe($antes['modificadores']);
});

it('deja creada pero desactivada la categoría de alcohol (C5)', function (): void {
    $this->seed(PerfilCafeteriaSeeder::class);

    $alcohol = Categoria::where('slug', 'bebidas-alcoholicas')->first();

    // Existe para que agregar la cerveza sea cargar un producto y no una
    // migración, pero apagada porque hoy no se vende.
    expect($alcohol)->not->toBeNull()
        ->and($alcohol->activa)->toBeFalse();
});

it('enciende el menú público en las tiendas existentes (D7)', function (): void {
    $this->seed(TiendaSeeder::class);
    $this->seed(PerfilCafeteriaSeeder::class);

    $tienda = Tienda::firstOrFail();

    expect($tienda->catalogo_activo)->toBeTrue()
        ->and($tienda->catalogo_publicar_por_defecto)->toBeTrue();
});

it('engancha cada grupo de modificadores a los tipos correctos', function (): void {
    $this->seed(PerfilCafeteriaSeeder::class);

    $leche = GrupoModificador::where('slug', 'tipo-de-leche')->firstOrFail();
    $slugs = $leche->tiposProducto()->pluck('slug')->sort()->values()->all();

    // "Tipo de leche" sirve a caliente y a fría sin duplicar las opciones:
    // esa es la razón de que la relación sea muchos a muchos (D5).
    expect($slugs)->toBe(['bebida-caliente', 'bebida-fria']);
});

it('modela el tipo de leche como modificador y no como atributo', function (): void {
    $this->seed(PerfilCafeteriaSeeder::class);

    $caliente = TipoProducto::where('slug', 'bebida-caliente')->firstOrFail();

    // La frontera de D5: si el tipo de leche fuera atributo de variante,
    // 3 tamaños × 5 leches × 5 extras darían 75 SKUs por bebida.
    expect($caliente->atributosDeVariante()->pluck('nombre')->all())->toBe(['Tamaño'])
        ->and(Atributo::where('nombre', 'Tipo de leche')->exists())->toBeFalse();
});

it('marca como informativo el atributo que no debe multiplicar variantes', function (): void {
    $this->seed(PerfilCafeteriaSeeder::class);

    $origen = Atributo::where('nombre', 'Origen del grano')->firstOrFail();

    expect($origen->genera_variante)->toBeFalse();
});
