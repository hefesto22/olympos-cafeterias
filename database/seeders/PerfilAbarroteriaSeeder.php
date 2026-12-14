<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\TipoProducto;
use App\Models\Unidad;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * PERFIL DE RUBRO — ABARROTERÍA (13-oct-2026).
 *
 * Segundo perfil del producto, y la prueba de que §1.1 aguanta: instalar una
 * abarrotería es ESTO más cargar los productos, sin una sola columna nueva en
 * `productos`.
 *
 *     POS_NEGOCIO=abarroteria
 *     php artisan pos:instalar
 *
 * ── Componible e idempotente, igual que el de cafetería ──────────────────
 * Todo hace match por slug o por clave natural. Los slugs de tipos y
 * categorías están elegidos para NO chocar con los de PerfilCafeteriaSeeder:
 * un `updateOrCreate` sobre el slug "bebidas" le cambiaría el padre a la
 * categoría de la cafetería. Hay un test que siembra los dos juntos.
 *
 * ── Lo que NO siembra ─────────────────────────────────────────────────────
 * Productos (eso es DemoAbarroteriaSeeder) y tasas de ISV por categoría. Qué
 * productos de la canasta básica van exentos lo define la ley y lo confirma
 * el contador de la tienda, no un seeder: la tasa se pone en cada producto.
 */
class PerfilAbarroteriaSeeder extends Seeder
{
    public function run(): void
    {
        $this->unidades();
        $tipos = $this->tiposProducto();
        $this->atributos($tipos);
        $this->categorias();

        $this->command?->info('✓ Perfil de abarrotería sembrado.');
    }

    /**
     * Unidades COMPARTIDAS entre rubros.
     *
     * `permite_fraccion` se asigna con updateOrCreate y no con firstOrCreate:
     * si la cafetería ya había sembrado "Libra" sin la bandera, la abarrotería
     * se la enciende. Una libra se parte, la venda quien la venda.
     */
    private function unidades(): void
    {
        foreach ([
            'Unidad'    => ['u', false],
            'Libra'     => ['lb', true],
            'Kilogramo' => ['kg', true],
            'Litro'     => ['L', true],
            'Paquete'   => ['paq', false],
            'Docena'    => ['doc', false],
            // 5-dic-2026: "debe poder venderse todo lo de un supermercado".
            // El cloro y el gas por galón, la tela y el lazo por yarda o por
            // metro, las especias por onza: todo se parte.
            'Galón' => ['gal', true],
            'Onza'  => ['oz', true],
            'Yarda' => ['yd', true],
            'Metro' => ['m', true],
        ] as $nombre => [$abreviatura, $fraccion]) {
            $unidad = Unidad::firstOrCreate(['nombre' => $nombre], ['abreviatura' => $abreviatura]);

            if ($fraccion && ! $unidad->permite_fraccion) {
                $unidad->update(['permite_fraccion' => true]);
            }
        }
    }

    /**
     * @return array<string, TipoProducto>
     */
    private function tiposProducto(): array
    {
        $tipos = [];

        foreach ([
            'abarrote' => 'Abarrote por presentación',
            'granel'   => 'Granel por peso',
            'articulo' => 'Artículo simple',
            // Tela, lazo, manguera, cadena: por yarda o metro, y el rollo
            // entero como empaque (5-dic-2026).
            'medida' => 'Por medida (yarda, metro)',
            // Combos y canastas de productos distintos (6-dic-2026): no
            // lleva existencia propia, descuenta de cada producto que trae.
            // La caja surtida de UN producto con sabores va en ese producto.
            'surtido' => 'Combo o canasta (productos distintos)',
        ] as $slug => $nombre) {
            $tipos[$slug] = TipoProducto::updateOrCreate(
                ['slug' => $slug],
                ['nombre' => $nombre, 'orden' => count($tipos), 'activo' => true, 'es_surtido' => $slug === 'surtido']
            );
        }

        return $tipos;
    }

    /**
     * La PRESENTACIÓN es el único atributo que genera variante en una
     * abarrotería: la Coca suelta y el fardo son dos SKU con su propio código
     * y su propio precio, pero salen de la misma existencia. Cuántas unidades
     * trae el fardo (12 o 24) NO va acá: cambia de un producto a otro, así que
     * se pone en la variante al cargar el producto.
     *
     * "Artículo simple" no lleva atributos: genera su variante única implícita
     * (clave_atributos = ''), igual que una dona en la cafetería.
     *
     * @param array<string, TipoProducto> $tipos
     */
    private function atributos(array $tipos): void
    {
        $definicion = [
            'abarrote' => [
                // De la más chica a la más grande (5-dic-2026: se sumaron la
                // bolsa de leche o de harina y el bulto de alimento o cemento;
                // 14-dic-2026: el medio cartón de huevos, que trae 15).
                ['nombre' => 'Presentación', 'genera_variante' => true, 'valores' => [
                    'Unidad', 'Bolsa', 'Paquete', 'Six pack', 'Docena', 'Medio cartón', 'Cartón', 'Fardo', 'Caja', 'Bulto',
                ]],
                // 6-dic-2026: la malteada de vainilla, chocolate y fresa en UN
                // producto. Cada sabor con su código y su existencia; los
                // valores se escriben en el producto, no hay lista fija.
                ['nombre' => 'Sabor o variedad', 'genera_variante' => true, 'valores_libres' => true, 'valores' => []],
            ],
            'granel' => [
                // Las medidas con que se compra y se vende el grano en el país.
                ['nombre' => 'Presentación', 'genera_variante' => true, 'valores' => [
                    'Libra', 'Arroba', 'Quintal',
                ]],
            ],
            'medida' => [
                ['nombre' => 'Presentación', 'genera_variante' => true, 'valores' => [
                    'Yarda', 'Metro', 'Rollo',
                ]],
            ],
        ];

        foreach ($definicion as $slugTipo => $atributos) {
            foreach ($atributos as $orden => $datos) {
                $atributo = Atributo::updateOrCreate(
                    ['tipo_producto_id' => $tipos[$slugTipo]->id, 'nombre' => $datos['nombre']],
                    ['orden' => $orden, 'genera_variante' => $datos['genera_variante'], 'valores_libres' => $datos['valores_libres'] ?? false]
                );

                foreach ($datos['valores'] as $ordenValor => $valor) {
                    // De la presentación chica a la grande: así sale en la
                    // matriz y en la pantalla de venta.
                    AtributoValor::sembrar($atributo->id, $valor, $ordenValor);
                }
            }
        }
    }

    /**
     * Las góndolas de una abarrotería, en el orden en que se recorren.
     */
    private function categorias(): void
    {
        $arbol = [
            'Granos básicos' => [
                'Frijoles', 'Arroz', 'Maíz y harinas', 'Azúcar y sal',
            ],
            // 5-dic-2026: los departamentos de un supermercado (La Colonia)
            // que no tenía la abarrotería. Se venden por libra o por unidad.
            'Carnes' => [
                'Res', 'Cerdo', 'Pollo', 'Mariscos',
            ],
            'Frutas y verduras' => [
                'Frutas', 'Verduras',
            ],
            'Congelados' => [
                'Helados', 'Comidas congeladas',
            ],
            'Abarrotes' => [
                'Aceites y mantecas', 'Enlatados', 'Pastas y sopas', 'Café y bebidas en polvo', 'Condimentos y salsas',
            ],
            'Bebidas y refrescos' => [
                'Gaseosas', 'Jugos', 'Agua',
            ],
            'Lácteos, huevos y embutidos' => [
                'Leche', 'Quesos y mantequilla', 'Huevos', 'Embutidos',
            ],
            'Panadería y snacks' => [
                'Pan', 'Galletas', 'Boquitas', 'Golosinas',
            ],
            'Limpieza y hogar' => [
                'Detergentes', 'Desinfectantes', 'Papel y desechables',
            ],
            'Cuidado personal' => [
                'Jabón y champú', 'Higiene bucal', 'Pañales y toallas',
            ],
            'Mascotas' => [
                'Alimento para mascotas',
            ],
            // En Honduras van al 18 % de ISV: la tasa se pone en el producto.
            'Licores y cigarros' => [
                'Cervezas', 'Licores', 'Cigarros',
            ],
        ];

        $ordenRaiz = 0;

        foreach ($arbol as $nombreRaiz => $hijas) {
            $raiz = Categoria::updateOrCreate(
                ['slug' => Str::slug($nombreRaiz)],
                ['nombre' => $nombreRaiz, 'parent_id' => null, 'orden' => $ordenRaiz++, 'activa' => true]
            );

            foreach ($hijas as $ordenHija => $nombreHija) {
                Categoria::updateOrCreate(
                    ['slug' => Str::slug($nombreHija)],
                    ['nombre' => $nombreHija, 'parent_id' => $raiz->id, 'orden' => $ordenHija, 'activa' => true]
                );
            }
        }
    }
}
