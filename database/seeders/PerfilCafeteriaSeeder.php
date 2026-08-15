<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\GrupoModificador;
use App\Models\Modificador;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * PERFIL DE RUBRO — CAFETERÍA.
 *
 * Esta clase es la prueba de la tesis del producto (§1.1): instalar el sistema
 * en una cafetería tiene que ser ESTO más las fotos, no una rama de git.
 *
 *     php artisan db:seed --class=PerfilCafeteriaSeeder
 *
 * ── Componible e idempotente ──────────────────────────────────────────────
 * Todo hace match por slug o por clave natural, así que:
 *   - correrlo dos veces no duplica nada;
 *   - convive con PerfilPerfumeriaSeeder en la misma instalación sin pisar
 *     categorías, unidades ni tipos.
 * Es requisito duro: `tipos_producto` NO es global de la instalación, varios
 * tipos viven en la misma tienda a la vez.
 *
 * ── Lo que NO siembra ─────────────────────────────────────────────────────
 * Productos. Este seeder deja el ANDAMIO (tipos, atributos, categorías,
 * modificadores) para que la dueña cargue su menú real. Los productos de
 * ejemplo viven en DemoCafeteriaSeeder, que es para ver el sistema andando,
 * no para instalar un cliente.
 */
class PerfilCafeteriaSeeder extends Seeder
{
    public function run(): void
    {
        $this->unidades();
        $tipos = $this->tiposProducto();
        $this->atributos($tipos);
        $this->categorias();
        $this->modificadores($tipos);
        $this->configurarMenuPublico();

        $this->command?->info('✓ Perfil de cafetería sembrado.');
    }

    /**
     * Unidades COMPARTIDAS entre rubros: firstOrCreate para que sembrar un
     * segundo perfil no las duplique.
     */
    private function unidades(): void
    {
        foreach ([
            'Unidad'  => 'u',
            'Onza'    => 'oz',
            'Porción' => 'porc',
            'Libra'   => 'lb',
            'Gramo'   => 'g',
        ] as $nombre => $abreviatura) {
            Unidad::firstOrCreate(['nombre' => $nombre], ['abreviatura' => $abreviatura]);
        }
    }

    /**
     * @return array<string, TipoProducto>
     */
    private function tiposProducto(): array
    {
        $tipos = [];

        foreach ([
            'bebida-caliente' => 'Bebida caliente',
            'bebida-fria'     => 'Bebida fría',
            'reposteria'      => 'Repostería',
            'comida'          => 'Comida',
            'empacado'        => 'Empacado',
        ] as $slug => $nombre) {
            $tipos[$slug] = TipoProducto::updateOrCreate(
                ['slug' => $slug],
                ['nombre' => $nombre, 'orden' => count($tipos), 'activo' => true]
            );
        }

        return $tipos;
    }

    /**
     * Atributos por tipo.
     *
     * OJO con la frontera de D5: aquí SOLO va lo que define un SKU y un precio
     * base propio. El tipo de leche y el shot extra NO son atributos, son
     * modificadores — si fueran atributos, 3 tamaños × 5 leches × 5 extras
     * darían 75 variantes por bebida.
     *
     * @param array<string, TipoProducto> $tipos
     */
    private function atributos(array $tipos): void
    {
        $definicion = [
            'bebida-caliente' => [
                ['nombre' => 'Tamaño', 'genera_variante' => true, 'valores' => ['8 oz', '12 oz', '16 oz']],
                // Informativo: describe el grano, no multiplica el inventario.
                ['nombre' => 'Origen del grano', 'genera_variante' => false, 'valores' => ['Copán', 'Marcala', 'Santa Bárbara', 'Mezcla']],
            ],
            'bebida-fria' => [
                ['nombre' => 'Tamaño', 'genera_variante' => true, 'valores' => ['12 oz', '16 oz', '20 oz']],
            ],
            'empacado' => [
                ['nombre' => 'Presentación', 'genera_variante' => true, 'valores' => ['250 g', '500 g', '1 lb']],
                ['nombre' => 'Molienda', 'genera_variante' => true, 'valores' => ['Grano entero', 'Molido']],
            ],
            // Repostería y Comida no llevan atributos: cada producto genera
            // su variante única implícita (clave_atributos = '').
        ];

        foreach ($definicion as $slugTipo => $atributos) {
            foreach ($atributos as $orden => $datos) {
                $atributo = Atributo::updateOrCreate(
                    ['tipo_producto_id' => $tipos[$slugTipo]->id, 'nombre' => $datos['nombre']],
                    ['orden' => $orden, 'genera_variante' => $datos['genera_variante']]
                );

                foreach ($datos['valores'] as $ordenValor => $valor) {
                    AtributoValor::updateOrCreate(
                        ['atributo_id' => $atributo->id, 'valor' => $valor],
                        // El orden explícito importa: alfabéticamente "12 oz"
                        // iría antes que "8 oz" y el menú mentiría.
                        ['orden' => $ordenValor]
                    );
                }
            }
        }
    }

    /**
     * Árbol de categorías.
     *
     * La rama de bebidas alcohólicas se siembra DESACTIVADA (C5): la cafetería
     * todavía no vende alcohol pero va a hacerlo, y en Honduras esos ítems van
     * al 18% de ISV en vez del 15%. Dejarla creada significa que agregar la
     * cerveza es cargar un producto, no tocar código ni migrar nada.
     */
    private function categorias(): void
    {
        $arbol = [
            'Bebidas' => [
                'Café espresso'       => true,
                'Café de filtro'      => true,
                'Tés e infusiones'    => true,
                'Frappés y fríos'     => true,
                'Bebidas alcohólicas' => false,
            ],
            'Alimentos' => [
                'Repostería' => true,
                'Desayunos'  => true,
                'Sándwiches' => true,
            ],
            'Para llevar' => [
                'Café en grano' => true,
                'Embotellados'  => true,
            ],
        ];

        $ordenRaiz = 0;

        foreach ($arbol as $nombreRaiz => $hijas) {
            $raiz = Categoria::updateOrCreate(
                ['slug' => Str::slug($nombreRaiz)],
                ['nombre' => $nombreRaiz, 'parent_id' => null, 'orden' => $ordenRaiz++, 'activa' => true]
            );

            $ordenHija = 0;

            foreach ($hijas as $nombreHija => $activa) {
                Categoria::updateOrCreate(
                    ['slug' => Str::slug($nombreHija)],
                    ['nombre' => $nombreHija, 'parent_id' => $raiz->id, 'orden' => $ordenHija++, 'activa' => $activa]
                );
            }
        }
    }

    /**
     * Grupos de modificadores y sus opciones (D5).
     *
     * Todos los `precio_extra` van CON ISV INCLUIDO, igual que el precio de la
     * variante (§8.3 #2). La tasa la hereda de la variante de la línea: un shot
     * extra sobre un café al 15% va al 15%; sobre una cerveza al 18%, al 18%.
     *
     * @param array<string, TipoProducto> $tipos
     */
    private function modificadores(array $tipos): void
    {
        $grupos = [
            'tipo-de-leche' => [
                'nombre'   => 'Tipo de leche',
                'min'      => 0,
                'max'      => 1, // radio: una sola leche por bebida
                'tipos'    => ['bebida-caliente', 'bebida-fria'],
                'opciones' => [
                    'Entera'       => '0.00',
                    'Deslactosada' => '10.00',
                    'Almendra'     => '20.00',
                    'Avena'        => '25.00',
                    'Soya'         => '20.00',
                ],
            ],
            'extras' => [
                'nombre'   => 'Extras',
                'min'      => 0,
                'max'      => 5, // casillas múltiples
                'tipos'    => ['bebida-caliente', 'bebida-fria'],
                'opciones' => [
                    'Shot extra'         => '15.00',
                    'Crema batida'       => '15.00',
                    'Jarabe de vainilla' => '10.00',
                    'Jarabe de caramelo' => '10.00',
                    'Canela'             => '0.00',
                ],
            ],
            'preparacion' => [
                'nombre'   => 'Preparación',
                'min'      => 0,
                'max'      => 4,
                'tipos'    => ['bebida-caliente', 'bebida-fria', 'reposteria', 'comida'],
                'opciones' => [
                    'Sin azúcar'     => '0.00',
                    'Extra caliente' => '0.00',
                    'Poco hielo'     => '0.00',
                    'Para llevar'    => '0.00',
                ],
            ],
        ];

        $orden = 0;

        foreach ($grupos as $slug => $datos) {
            $grupo = GrupoModificador::updateOrCreate(
                ['slug' => $slug],
                [
                    'nombre'          => $datos['nombre'],
                    'min_selecciones' => $datos['min'],
                    'max_selecciones' => $datos['max'],
                    'orden'           => $orden++,
                    'activo'          => true,
                ]
            );

            $ordenOpcion = 0;

            foreach ($datos['opciones'] as $nombre => $precio) {
                Modificador::updateOrCreate(
                    ['grupo_modificador_id' => $grupo->id, 'nombre' => $nombre],
                    ['precio_extra' => $precio, 'orden' => $ordenOpcion++, 'activo' => true]
                );
            }

            /*
             * syncWithoutDetaching y no sync: si mañana PerfilPerfumeriaSeeder
             * engancha "Envoltura de regalo" a un tipo, volver a correr este
             * perfil no debe desengancharlo. Componibilidad.
             */
            $idsTipos = [];

            foreach ($datos['tipos'] as $slugTipo) {
                $idsTipos[$tipos[$slugTipo]->id] = ['orden' => $grupo->orden];
            }

            $grupo->tiposProducto()->syncWithoutDetaching($idsTipos);
        }
    }

    /**
     * D7: en una cafetería el menú ES la vitrina pública, así que se invierte
     * el default de §8.6 — todo lo que entra al menú se publica.
     *
     * Se hace por CONFIGURACIÓN de la tienda, no bifurcando código: la
     * perfumería deja esto apagado y sigue publicando uno por uno.
     */
    private function configurarMenuPublico(): void
    {
        Tienda::query()->update([
            'catalogo_activo'               => true,
            'catalogo_publicar_por_defecto' => true,
        ]);
    }
}
