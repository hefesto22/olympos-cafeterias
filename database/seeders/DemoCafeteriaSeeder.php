<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Atributo;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Services\Catalogo\GenerarVariantesService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * MENÚ DE EJEMPLO — para ver el sistema andando, NO para instalar un cliente.
 *
 *     php artisan db:seed --class=DemoCafeteriaSeeder
 *
 * Requiere que PerfilCafeteriaSeeder haya corrido antes.
 *
 * Demuestra los tres casos que el motor tiene que manejar sin bifurcar código:
 *
 *  1. Producto con UN atributo de variante → un latte con 3 tamaños.
 *  2. Producto SIN atributos → un croissant con su variante única implícita.
 *  3. Producto con DOS atributos → café en grano, 3 presentaciones × 2
 *     moliendas = 6 variantes, y con `controla_existencia = true` porque es
 *     retail empacado de verdad. El latte de al lado la tiene en false (C1).
 *     Esa mezcla en la misma instalación es la prueba de la tesis de §1.1.
 */
class DemoCafeteriaSeeder extends Seeder
{
    public function __construct(private readonly GenerarVariantesService $generador) {}

    public function run(): void
    {
        $unidad = Unidad::where('nombre', 'Unidad')->firstOrFail();
        $libra = Unidad::where('nombre', 'Libra')->firstOrFail();

        // 1 — Un atributo de variante: tamaño.
        $this->crear(
            nombre: 'Latte',
            tipoSlug: 'bebida-caliente',
            categoriaSlug: 'cafe-espresso',
            unidadId: $unidad->id,
            descripcion: 'Espresso doble con leche vaporizada y una capa fina de espuma.',
            atributos: ['Tamaño'],
            precios: ['8 oz' => ['45.00', '12.0000'], '12 oz' => ['55.00', '15.0000'], '16 oz' => ['65.00', '18.0000']],
        );

        $this->crear(
            nombre: 'Americano',
            tipoSlug: 'bebida-caliente',
            categoriaSlug: 'cafe-espresso',
            unidadId: $unidad->id,
            descripcion: 'Espresso con agua caliente.',
            atributos: ['Tamaño'],
            precios: ['8 oz' => ['30.00', '7.0000'], '12 oz' => ['38.00', '9.0000'], '16 oz' => ['45.00', '11.0000']],
        );

        $this->crear(
            nombre: 'Frappé de caramelo',
            tipoSlug: 'bebida-fria',
            categoriaSlug: 'frappes-y-frios',
            unidadId: $unidad->id,
            descripcion: 'Café frío licuado con hielo, caramelo y crema batida.',
            atributos: ['Tamaño'],
            precios: ['12 oz' => ['75.00', '22.0000'], '16 oz' => ['85.00', '26.0000'], '20 oz' => ['95.00', '30.0000']],
        );

        // 2 — Sin atributos: variante única implícita, clave_atributos = ''.
        $this->crear(
            nombre: 'Croissant de mantequilla',
            tipoSlug: 'reposteria',
            categoriaSlug: 'reposteria',
            unidadId: $unidad->id,
            descripcion: 'Hojaldre horneado el mismo día.',
            atributos: [],
            precios: ['' => ['45.00', '14.0000']],
        );

        // 3 — Dos atributos + SÍ controla existencia: es retail empacado.
        $this->crear(
            nombre: 'Café en grano Marcala',
            tipoSlug: 'empacado',
            categoriaSlug: 'cafe-en-grano',
            unidadId: $libra->id,
            descripcion: 'Tueste medio, notas a chocolate y cítricos. Cosecha de altura.',
            atributos: ['Presentación', 'Molienda'],
            precios: [
                '250 g · Grano entero' => ['180.00', '95.0000'],
                '250 g · Molido'       => ['180.00', '95.0000'],
                '500 g · Grano entero' => ['330.00', '180.0000'],
                '500 g · Molido'       => ['330.00', '180.0000'],
                '1 lb · Grano entero'  => ['300.00', '165.0000'],
                '1 lb · Molido'        => ['300.00', '165.0000'],
            ],
            controlaExistencia: true,
        );

        $this->command?->info('✓ Menú de ejemplo cargado.');
    }

    /**
     * @param array<int, string> $atributos nombres de los atributos que generan variante
     * @param array<string, array{0: string, 1: string}> $precios nombre_variante => [precio, costo]
     */
    private function crear(
        string $nombre,
        string $tipoSlug,
        string $categoriaSlug,
        int $unidadId,
        string $descripcion,
        array $atributos,
        array $precios,
        bool $controlaExistencia = false,
    ): void {
        $tipo = TipoProducto::where('slug', $tipoSlug)->firstOrFail();
        $categoria = Categoria::where('slug', $categoriaSlug)->firstOrFail();

        $producto = Producto::updateOrCreate(
            ['slug' => Str::slug($nombre)],
            [
                'tipo_producto_id'     => $tipo->id,
                'categoria_id'         => $categoria->id,
                'unidad_id'            => $unidadId,
                'nombre'               => $nombre,
                'descripcion'          => $descripcion,
                'activo'               => true,
                'publicar_en_catalogo' => true,
                'orden_menu'           => 0,
            ]
        );

        /** @var array<int, array<int, int>> $grupos */
        $grupos = [];

        foreach ($atributos as $nombreAtributo) {
            $atributo = Atributo::where('tipo_producto_id', $tipo->id)
                ->where('nombre', $nombreAtributo)
                ->firstOrFail();

            $grupos[] = $atributo->valores()->pluck('id')->all();
        }

        $variantes = $this->generador->paraProducto($producto, $grupos, [
            'precio_venta'        => '0.00',
            'costo'               => '0.0000',
            'tasa_isv'            => config('honduras.impuestos.isv.tasa_general'),
            'controla_existencia' => $controlaExistencia,
            'activo'              => true,
        ]);

        /*
         * El servicio crea el CONJUNTO correcto de variantes; el precio y el
         * costo se ponen después, uno por uno. Es a propósito: un latte de
         * 8 oz no cuesta lo mismo que uno de 16, así que un precio único para
         * toda la combinación sería mentira. En el panel esto va a ser una
         * tabla editable con una fila por variante.
         */
        $variantes->each(function (Variante $variante) use ($precios): void {
            $clave = $variante->nombre_variante ?? '';

            if (! isset($precios[$clave])) {
                return;
            }

            [$precio, $costo] = $precios[$clave];
            $variante->update(['precio_venta' => $precio, 'costo' => $costo]);
        });
    }
}
