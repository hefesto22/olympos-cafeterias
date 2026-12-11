<?php

declare(strict_types=1);

use App\Models\Atributo;
use App\Models\Categoria;
use App\Models\TipoProducto;
use App\Models\Unidad;
use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\PerfilCafeteriaSeeder;

/*
|--------------------------------------------------------------------------
| PERFIL DE ABARROTERÍA (13-oct-2026)
|--------------------------------------------------------------------------
| El segundo perfil es la prueba real de §1.1: si instalar una abarrotería
| hubiera pedido una columna nueva en `productos`, el diseño habría fallado.
*/

it('siembra el andamio del rubro', function (): void {
    $this->seed(PerfilAbarroteriaSeeder::class);

    $presentacion = Atributo::query()
        ->whereHas('tipoProducto', fn ($q) => $q->where('slug', 'abarrote'))
        ->where('nombre', 'Presentación')
        ->firstOrFail();

    // 6-dic-2026: más la caja surtida, que no lleva existencia propia.
    expect(TipoProducto::count())->toBe(5)
        ->and(TipoProducto::where('slug', 'surtido')->value('es_surtido'))->toBeTrue()
        ->and(TipoProducto::where('slug', 'abarrote')->value('es_surtido'))->toBeFalse()
        ->and(Categoria::whereNull('parent_id')->count())->toBe(12)
        ->and($presentacion->genera_variante)->toBeTrue()
        ->and($presentacion->valores()->pluck('valor')->all())->toContain('Unidad', 'Fardo', 'Caja');
});

it('la libra se vende con decimales y la unidad no', function (): void {
    $this->seed(PerfilAbarroteriaSeeder::class);

    expect(Unidad::where('nombre', 'Libra')->firstOrFail()->permite_fraccion)->toBeTrue()
        ->and(Unidad::where('nombre', 'Unidad')->firstOrFail()->permite_fraccion)->toBeFalse();
});

it('es idempotente: correrlo dos veces no duplica nada', function (): void {
    $this->seed(PerfilAbarroteriaSeeder::class);

    $antes = [TipoProducto::count(), Categoria::count(), Atributo::count(), Unidad::count()];

    $this->seed(PerfilAbarroteriaSeeder::class);

    expect([TipoProducto::count(), Categoria::count(), Atributo::count(), Unidad::count()])->toBe($antes);
});

it('convive con la cafetería sin pisarle ni un tipo ni una categoría', function (): void {
    $this->seed(PerfilCafeteriaSeeder::class);

    $cafeteria = [
        'tipos'      => TipoProducto::count(),
        'categorias' => Categoria::count(),
        // La raíz de cada hija de la cafetería, para ver que nadie la movió.
        'padres' => Categoria::query()->whereNotNull('parent_id')->pluck('parent_id', 'slug')->all(),
    ];

    $this->seed(PerfilAbarroteriaSeeder::class);

    $padresDespues = Categoria::query()
        ->whereIn('slug', array_keys($cafeteria['padres']))
        ->pluck('parent_id', 'slug')
        ->all();

    ksort($padresDespues);
    ksort($cafeteria['padres']);

    expect(TipoProducto::count())->toBe($cafeteria['tipos'] + 5)
        ->and(Categoria::count())->toBe($cafeteria['categorias'] + 12 + 38)
        ->and($padresDespues)->toBe($cafeteria['padres'])
        // La libra de la cafetería queda fraccionable: se parte, la venda quien la venda.
        ->and(Unidad::where('nombre', 'Libra')->count())->toBe(1)
        ->and(Unidad::where('nombre', 'Libra')->firstOrFail()->permite_fraccion)->toBeTrue();
});
