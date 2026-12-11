<?php

declare(strict_types=1);

use Database\Seeders\PerfilAbarroteriaSeeder;
use Database\Seeders\PerfilCafeteriaSeeder;

/*
|--------------------------------------------------------------------------
| Tipo de negocio de la instalación
|--------------------------------------------------------------------------
|
| Olympo POS se construye una vez y se instala muchas veces (§1.1). Para qué
| negocio es ESTA instalación se elige, no se programa:
|
|     Panel → Sistema → Tipo de negocio      (13-oct-2026)
|     php artisan pos:instalar abarroteria   (lo mismo, desde la terminal)
|
| POS_NEGOCIO en el .env es solo el valor de arranque: manda mientras nadie
| haya elegido uno en el panel. Lo elegido se guarda en `configuracion_sistema`.
|
| ── Por qué NO es un enum de rubro ────────────────────────────────────────
| §1.1 prohíbe que el código pregunte `if ($rubro === 'abarroteria')`. Cada
| negocio de esta lista es solo CONFIGURACIÓN: qué perfil se siembra, con qué
| valores arranca la tienda, qué módulos se ven y cómo se llama el catálogo.
| El código pregunta por capacidades —`Negocio::actual()->usa('inventario')`,
| `$tienda->modo_venta`— y nunca por el nombre del rubro.
|
| Agregar una perfumería mañana es: su seeder + una entrada en este arreglo.
|
| ── Por instalación, no por sucursal ──────────────────────────────────────
| El catálogo es global (`productos` no tiene `tienda_id`, §8.7 #2): una
| instalación no puede tener una sucursal cafetería y otra abarrotería sin
| mezclar los productos de las dos en la misma caja.
|
*/

return [

    'negocio' => env('POS_NEGOCIO', 'cafeteria'),

    /*
    |--------------------------------------------------------------------------
    | Servidor local en la tienda (3-dic-2026)
    |--------------------------------------------------------------------------
    | El supermercado de Cololaca corre el sistema en la computadora de caja,
    | con Windows, para vender aunque se vaya el internet. Ahí no hay Redis ni
    | Horizon (piden pcntl/posix, que Windows no tiene) ni `df`, y el respaldo
    | lo hace el script de PowerShell del kit (instalacion/windows). Con esto
    | en true, el programador y las revisiones de salud no corren lo que en
    | esa máquina fallaría cada minuto llenando el log.
    */
    'servidor_local' => (bool) env('POS_SERVIDOR_LOCAL', false),

    /*
    | Actualizaciones automáticas (5-dic-2026): dónde deja el actualizador de
    | Windows su estado.json y dónde lee el aviso de "instalar ahora". Vacío =
    | C:\olympo\actualizaciones (la carpeta de al lado de la app).
    */
    'actualizaciones' => [
        'carpeta' => env('POS_ACTUALIZACIONES_CARPETA', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Copia de consulta en la nube (4-dic-2026)
    |--------------------------------------------------------------------------
    | "Tienda principal, VPS recibe": la tienda vende con su servidor local y
    | el VPS recibe una COPIA por replicación de PostgreSQL. Esa copia es de
    | SOLO CONSULTA: la dueña ve ventas, existencias y reportes desde el
    | celular fuera de la tienda, pero no vende ni cambia nada — una escritura
    | en la copia chocaría con lo que llega de la tienda y cortaría la
    | replicación. Con esto en true:
    |   · todo permiso que no sea "ver" se niega (AppServiceProvider),
    |   · la cajera no entra (no tiene nada que consultar desde afuera),
    |   · el panel muestra arriba que es una copia y de cuándo es el último dato.
    | La base además lo garantiza: el usuario de la app solo tiene SELECT.
    */
    'espejo' => (bool) env('POS_ESPEJO', false),

    'negocios' => [

        'cafeteria' => [
            'nombre'      => 'Cafetería',
            'icono'       => 'heroicon-o-cake',
            'descripcion' => 'Menú de tarjetas que se tocan, extras por bebida (leche, shot) y vitrina pública. Sin inventario.',
            'perfil'      => PerfilCafeteriaSeeder::class,

            /*
             * Valores con los que queda la tienda al instalar, y los que trae
             * el formulario al crear una sucursal nueva. La dueña los puede
             * cambiar después desde Configuración → Tiendas.
             */
            'tienda' => [
                'modo_venta'                    => 'menu',
                'catalogo_activo'               => true,
                'catalogo_publicar_por_defecto' => true,
                'permitir_existencia_negativa'  => false,
                'factura_a_pedido'              => false,
            ],

            // C1 (15-ago-2026): el menú no lleva existencias.
            'controla_existencia' => false,

            /*
             * Cómo se cierra el precio que CALCULA el sistema (sugerido, por
             * ganancia). La cafetería: hacia arriba a L 0.50, lo que se puede
             * dar de vuelto sin monedas de 5 y 10 centavos.
             */
            'redondeo_precio' => ['paso' => '0.50', 'modo' => 'arriba'],

            'modulos' => [
                'modificadores' => true,
                'inventario'    => false,
                'gastos'        => false,
                'marcas'        => true,
            ],

            'textos' => [
                'catalogo'         => 'menú',
                'catalogo_digital' => 'Menú digital',
                'productos'        => 'Productos del menú',
                'reportes'         => 'Reportes del menú',

                // Ejemplos del formulario de productos.
                'columna_variante'    => 'Combinación',
                'ejemplo_producto'    => 'Ej: Latte',
                'ejemplo_descripcion' => 'Espresso doble con leche vaporizada.',
                'ejemplo_tipos'       => 'Bebida caliente, Repostería, Empacado…',
                'ayuda_marca'         => 'Opcional. Una cafetería casi no la usa.',
            ],
        ],

        'abarroteria' => [
            'nombre'      => 'Abarrotería',
            'icono'       => 'heroicon-o-shopping-cart',
            'descripcion' => 'Caja con escáner, venta por libra, fardos que descuentan unidades, inventario por entradas, gastos y factura o recibo.',
            'perfil'      => PerfilAbarroteriaSeeder::class,

            'tienda' => [
                /*
                 * Cientos de productos empacados con código de barras: se
                 * cobra escaneando, no tocando tarjetas. La cuadrícula de 3,000
                 * productos no cabe en pantalla ni en un render (§1.5).
                 */
                'modo_venta' => 'escaner',

                // La vitrina existe, pero la dueña decide qué publica (§8.6).
                'catalogo_activo'               => false,
                'catalogo_publicar_por_defecto' => false,

                /*
                 * 5-dic-2026 (cambia lo del 13-oct): NO se vende lo que el
                 * sistema dice que no hay. "Solo hay X disponibles": para
                 * vender más, primero se ajusta el inventario.
                 */
                'permitir_existencia_negativa' => false,

                // 13-oct-2026: "factura con CAI o solo recibo", venta por venta.
                'factura_a_pedido' => true,

                // 6-dic-2026: "que todo sea en mayúsculas, menos los códigos
                // de barras". Productos, sabores, categorías, marcas,
                // proveedores y clientes.
                'mayusculas' => true,
            ],

            // 13-oct-2026: la abarrotería sí lleva existencias, por entradas.
            'controla_existencia' => true,

            /*
             * 6-dic-2026: el producto nuevo ya nace como abarrote, con sus
             * sabores y presentaciones a la vista: casi todo en un súper se
             * vende por unidad, caja o fardo. Se cambia si es otra cosa.
             */
            'tipo_por_defecto' => 'abarrote',

            /*
             * 11-dic-2026: el producto que se crea sin salir de la entrada (y
             * el que llega en el Excel de la primera carga). Cómo se vende →
             * el tipo de donde salen sus presentaciones: por unidad, con su
             * caja o su fardo; por libra, con su arroba o su quintal. Sin
             * esta clave, el código desconocido solo se avisa.
             */
            'alta_rapida' => ['Unidad' => 'abarrote', 'Libra' => 'granel'],

            /*
             * 6-dic-2026: "los precios de venta siempre cerrados al lempira
             * más cercano": .50 o más sube, .49 o menos baja (138.50 → 139;
             * 138.49 → 138). Solo el precio que calcula el sistema; el que la
             * dueña escribe a mano queda como lo escribió.
             */
            'redondeo_precio' => ['paso' => '1.00', 'modo' => 'cercano'],

            /*
             * 6 y 10-dic-2026: "los costos que coloque siempre los colocarán
             * con ISV si es gravado; si es exento, solo el costo". Las
             * facturas del súper traen el precio con el ISV adentro. Se
             * escribe así y se guarda dividido entre (1 + tasa), para que el
             * sugerido no le sume el 15 % dos veces y el margen cuadre.
             */
            'costo_con_isv' => true,

            'modulos' => [
                'modificadores' => false,
                'inventario'    => true,
                // 5-dic-2026: "eso de gastos no tiene lógica, ellos no lo
                // verán". Se puede encender sin migrar nada.
                'gastos' => false,
                // 5-dic-2026: "marcas no es necesario para el súper, no se
                // muestra". La columna sigue: se puede encender sin migrar.
                'marcas' => false,
            ],

            'textos' => [
                'catalogo'         => 'catálogo',
                'catalogo_digital' => 'Catálogo digital',
                'productos'        => 'Productos',
                'reportes'         => 'Reportes de ventas',

                'columna_variante'    => 'Presentación',
                'ejemplo_producto'    => 'Ej: Coca-Cola 600 ml',
                'ejemplo_descripcion' => 'Gaseosa sabor original, botella plástica.',
                'ejemplo_tipos'       => 'Abarrote por presentación (unidad y fardo), Granel por peso, Artículo simple',
                'ayuda_marca'         => 'Opcional. Sirve para encontrar el producto por marca.',
            ],
        ],

    ],

];
