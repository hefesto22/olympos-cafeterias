<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Inventario\LineaDeEntrada;
use App\Domain\ValueObjects\CodigoBarras;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\Entrada;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\User;
use App\Models\Variante;
use App\Services\Catalogo\CodigosDeBarraService;
use App\Services\Catalogo\GenerarVariantesService;
use App\Services\Inventario\RegistrarEntradaService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * ABARROTERÍA DE EJEMPLO — para ver el sistema andando, NO para instalar un
 * cliente.
 *
 *     php artisan db:seed --class=DemoAbarroteriaSeeder
 *
 * Requiere PerfilAbarroteriaSeeder (lo deja `pos:instalar`) y un usuario.
 *
 * Arma los casos que la caja tiene que aguantar:
 *   · gaseosa por unidad y por fardo de 12, con la MISMA existencia;
 *   · frijol a granel por libra (exento), arroba y quintal;
 *   · aceite por unidad, cerveza al 18 % y huevos por unidad o cartón;
 * y les registra una entrada inicial para que haya existencia y costo.
 *
 * Los códigos de barra son INTERNOS (prefijo 02 de GS1, uso propio de la
 * tienda, §9.F8) con su dígito verificador calculado: no se clona el código
 * de ningún producto real.
 */
class DemoAbarroteriaSeeder extends Seeder
{
    private int $siguienteCodigo = 1;

    public function __construct(
        private readonly GenerarVariantesService $generador,
        private readonly CodigosDeBarraService $codigos,
    ) {}

    public function run(): void
    {
        $tienda = Tienda::query()->activas()->firstOrFail();
        $usuario = User::query()->orderBy('id')->firstOrFail();

        $gaseosa = $this->producto('Gaseosa cola 600 ml', 'abarrote', 'gaseosas', 'Unidad', [
            'Unidad' => ['25.00', '0.1500', null],
            'Fardo'  => ['270.00', '0.1500', ['Unidad', '12']],
        ]);

        $frijol = $this->producto('Frijol rojo', 'granel', 'frijoles', 'Libra', [
            'Libra'   => ['18.00', '0.0000', null],
            'Arroba'  => ['425.00', '0.0000', ['Libra', '25']],
            'Quintal' => ['1650.00', '0.0000', ['Libra', '100']],
        ]);

        $arroz = $this->producto('Arroz blanco', 'granel', 'arroz', 'Libra', [
            'Libra' => ['16.00', '0.0000', null],
        ]);

        $aceite = $this->producto('Aceite vegetal 750 ml', 'articulo', 'aceites-y-mantecas', 'Unidad', [
            '' => ['68.00', '0.1500', null],
        ]);

        $cerveza = $this->producto('Cerveza nacional 355 ml', 'abarrote', 'cervezas', 'Unidad', [
            'Unidad'   => ['30.00', '0.1800', null],
            'Six pack' => ['170.00', '0.1800', ['Unidad', '6']],
        ]);

        $huevos = $this->producto('Huevos', 'abarrote', 'huevos', 'Unidad', [
            'Unidad' => ['5.00', '0.0000', null],
            'Cartón' => ['135.00', '0.0000', ['Unidad', '30']],
        ]);

        /*
         * Una entrada inicial: sin existencia, todo saldría "por revisar".
         * Una sola vez: correr el demo de nuevo no duplica el inventario.
         */
        if (Entrada::query()->where('documento_proveedor', 'DEMO-0001')->doesntExist()) {
            app(RegistrarEntradaService::class)->registrar(
                tienda: $tienda,
                usuario: $usuario,
                fecha: Carbon::today(),
                lineas: [
                    new LineaDeEntrada($gaseosa['Fardo']->id, '10', '216.00'),
                    new LineaDeEntrada($frijol['Quintal']->id, '1', '1300.00'),
                    new LineaDeEntrada($arroz['Libra']->id, '50', '11.50'),
                    new LineaDeEntrada($aceite['']->id, '24', '52.00'),
                    new LineaDeEntrada($cerveza['Six pack']->id, '8', '138.00'),
                    new LineaDeEntrada($huevos['Cartón']->id, '4', '105.00'),
                ],
                proveedor: 'Distribuidora de ejemplo',
                documentoProveedor: 'DEMO-0001',
                notas: 'Inventario inicial del demo',
            );
        }

        $this->command?->info('✓ Abarrotería de ejemplo: 6 productos, 11 presentaciones y una entrada inicial.');
    }

    /**
     * @param array<string, array{0: string, 1: string, 2: array{0: string, 1: string}|null}> $presentaciones
     *                                                                                                        valor de Presentación => [precio, tasa, [base, factor]|null]
     *
     * @return array<string, Variante>
     */
    private function producto(string $nombre, string $tipoSlug, string $categoriaSlug, string $unidad, array $presentaciones): array
    {
        $tipo = TipoProducto::where('slug', $tipoSlug)->firstOrFail();

        $producto = Producto::updateOrCreate(
            ['slug' => Str::slug($nombre)],
            [
                'tipo_producto_id' => $tipo->id,
                'categoria_id'     => Categoria::where('slug', $categoriaSlug)->firstOrFail()->id,
                'unidad_id'        => Unidad::where('nombre', $unidad)->firstOrFail()->id,
                'nombre'           => $nombre,
                'activo'           => true,
            ]
        );

        $variantes = [];

        foreach ($presentaciones as $valor => [$precio, $tasa]) {
            $grupos = [];

            if ($valor !== '') {
                $valorId = (int) AtributoValor::query()
                    ->whereHas('atributo', fn ($q) => $q->where('tipo_producto_id', $tipo->id)->where('nombre', 'Presentación'))
                    ->where('valor', $valor)
                    ->value('id');
                $grupos = [[$valorId]];
            }

            $variante = $this->generador->paraProducto($producto, $grupos, [
                'precio_venta'        => $precio,
                'costo'               => '0',
                'tasa_isv'            => $tasa,
                'controla_existencia' => true,
                'activo'              => true,
            ])->firstOrFail();

            /*
             * El grano a granel lleva UN código, el de la libra: la arroba y
             * el quintal lo comparten y la caja pregunta cuál (5-dic-2026). Lo
             * empacado sí trae el suyo de fábrica (el fardo, el cartón).
             */
            $esEmpaque = ($presentaciones[$valor][2] ?? null) !== null;

            if (! $esEmpaque || $tipoSlug !== 'granel') {
                $this->codigos->asignarPrincipal($variante, $this->codigoInterno());
            }

            $variantes[$valor] = $variante;
        }

        foreach ($presentaciones as $valor => [, , $base]) {
            if ($base !== null) {
                $this->generador->enlazarPresentacion($variantes[$valor]->refresh(), $variantes[$base[0]]->refresh(), $base[1]);
            }
        }

        return $variantes;
    }

    /**
     * EAN-13 interno: 02 + 0 (tienda) + 9 dígitos + verificador calculado.
     */
    private function codigoInterno(): string
    {
        $doce = '020'.str_pad((string) $this->siguienteCodigo++, 9, '0', STR_PAD_LEFT);

        return $doce.CodigoBarras::digitoVerificador($doce);
    }
}
