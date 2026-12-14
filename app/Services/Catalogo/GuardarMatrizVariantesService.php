<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Exceptions\CatalogoException;
use App\Domain\ValueObjects\CodigoBarras;
use App\Models\Producto;
use App\Models\Variante;
use Illuminate\Support\Facades\DB;

/**
 * Traduce la matriz que dejó el formulario (§10.7) en variantes persistidas.
 *
 * Vive en Services y no en un trait de la Page por §11: la Page es
 * orquestación delgada, el dominio va acá. De paso queda analizable por
 * PHPStan —`app/Filament/Resources/*​/Pages/*` está excluido— y testeable sin
 * levantar Livewire.
 *
 * La escritura real la hace GenerarVariantesService, que sigue siendo la única
 * puerta que toca `variantes` (§11). Este servicio solo sabe leer el formato
 * del formulario.
 */
final class GuardarMatrizVariantesService
{
    public function __construct(
        private readonly GenerarVariantesService $generador,
        private readonly CodigosDeBarraService $codigos,
    ) {}

    /**
     * Todo en una transacción (13-oct-2026): si el código de barras de la
     * quinta fila ya lo tiene otro producto, no quedan cuatro filas guardadas
     * y una a medias.
     *
     * @param array<int, mixed> $matriz filas tal como las dejó el formulario
     */
    public function guardar(Producto $producto, array $matriz): void
    {
        if ($matriz === []) {
            return;
        }

        DB::transaction(function () use ($producto, $matriz): void {
            $this->guardarEnTransaccion($producto, $matriz);
        });
    }

    /**
     * @param array<int, mixed> $matriz
     */
    private function guardarEnTransaccion(Producto $producto, array $matriz): void
    {
        $matriz = $this->compartirCodigoConLaPrincipal($matriz);
        $this->rechazarCodigosRepetidos($matriz);

        $clavesVigentes = [];

        /** @var array<string, array{variante: Variante, fila: array<string, mixed>}> $guardadas */
        $guardadas = [];

        foreach ($matriz as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $valores = array_map(intval(...), array_values((array) ($fila['valores'] ?? [])));
            $clave = Variante::construirClaveAtributos($valores);
            $clavesVigentes[] = $clave;

            /*
             * La fila es una variante que ya existe con OTRA combinación: la
             * «Unidad» con mercadería que pasa a «Vainilla · Unidad» al
             * agregarle sabores (6-dic-2026). Se le cambia la clave para que
             * conserve su existencia, sus códigos y sus ventas.
             */
            if (is_numeric($fila['variante_id'] ?? null)) {
                $existente = Variante::query()
                    ->where('producto_id', $producto->id)
                    ->find((int) $fila['variante_id']);

                if ($existente instanceof Variante && $existente->clave_atributos !== $clave) {
                    $this->generador->reclavar($existente, $valores);
                }
            }

            /*
             * Cada fila es UNA combinación ya resuelta. Se pasa como grupos de
             * un solo valor cada uno para que el producto cartesiano devuelva
             * exactamente esa fila: así el servicio generador sigue siendo el
             * único que sabe construir claves, nombres y SKUs.
             */
            $grupos = array_map(static fn (int $id): array => [$id], $valores);

            $variante = $this->generador->paraProducto(
                $producto,
                $grupos,
                $this->datosDe($fila),
            )->first();

            if ($variante instanceof Variante) {
                /** @var array<string, mixed> $fila */
                $guardadas[$clave] = ['variante' => $variante, 'fila' => $fila];
            }
        }

        /*
         * Segunda pasada: los códigos de barra y las presentaciones. Va
         * DESPUÉS porque el fardo puede apuntar a la Coca suelta de una fila
         * que todavía no existía cuando se guardó el fardo.
         *
         * Solo se tocan si la fila trae la clave: una matriz armada antes de
         * estos campos (o un test viejo) no borra códigos que no conoce. Lo
         * mismo los otros códigos (6-dic-2026): sin la lista, quedan como
         * estaban.
         */
        $codigos = [];

        foreach ($guardadas as ['variante' => $variante, 'fila' => $fila]) {
            $codigos[] = [
                'variante'  => $variante,
                'principal' => array_key_exists('codigo', $fila) ? (is_string($fila['codigo']) ? $fila['codigo'] : '') : null,
                'extras'    => self::extrasDe($fila),
            ];
        }

        $this->codigos->sincronizar($codigos);

        foreach ($guardadas as ['variante' => $variante, 'fila' => $fila]) {
            if (! array_key_exists('base', $fila)) {
                continue;
            }

            $claveBase = is_scalar($fila['base']) ? (string) $fila['base'] : '';
            $base = $claveBase !== '' ? ($guardadas[$claveBase]['variante'] ?? null) : null;
            $factor = is_scalar($fila['factor_base'] ?? null) ? (string) $fila['factor_base'] : '1';

            $this->generador->enlazarPresentacion($variante->refresh(), $base?->refresh(), $factor);
        }

        /*
         * Lo que la dueña borró de la matriz se APAGA, no se elimina: puede
         * tener ventas históricas colgando y borrarlo dejaría líneas apuntando
         * a la nada (§8.4, snapshots inmutables).
         */
        // La caja surtida no sale de la matriz: la maneja SurtidoService.
        $this->generador->desactivarSobrantes($producto, [...$clavesVigentes, Variante::CLAVE_SURTIDA]);
    }

    /**
     * Un empaque con el MISMO código que su principal no es un error: es la
     * arroba que usa el código de la libra (5-dic-2026, "es un solo producto
     * con sus presentaciones, no hay necesidad de un código para cada una").
     * Se guarda sin código propio, y la caja pregunta la presentación.
     *
     * @param array<int, mixed> $matriz
     *
     * @return array<int, mixed>
     */
    private function compartirCodigoConLaPrincipal(array $matriz): array
    {
        $codigoPorClave = [];

        foreach ($matriz as $fila) {
            if (is_array($fila) && isset($fila['clave']) && is_string($fila['codigo'] ?? null)) {
                $codigoPorClave[(string) $fila['clave']] = CodigoBarras::normalizar($fila['codigo']);
            }
        }

        foreach ($matriz as $indice => $fila) {
            if (! is_array($fila) || ! is_string($fila['codigo'] ?? null) || ! is_scalar($fila['base'] ?? null) || (string) $fila['base'] === '') {
                continue;
            }

            $propio = CodigoBarras::normalizar($fila['codigo']);

            if ($propio !== '' && $propio === ($codigoPorClave[(string) $fila['base']] ?? null)) {
                $matriz[$indice]['codigo'] = '';
            }
        }

        return $matriz;
    }

    /**
     * Dos filas del mismo producto con el mismo código: se rechaza antes de
     * escribir nada. La base también lo impediría, pero con un error que no
     * dice qué fila. Cuentan también los otros códigos de cada fila; uno que
     * repite el principal de SU fila no es error: es el mismo.
     *
     * @param array<int, mixed> $matriz
     */
    private function rechazarCodigosRepetidos(array $matriz): void
    {
        $vistos = [];

        foreach ($matriz as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $deLaFila = is_string($fila['codigo'] ?? null) ? [CodigoBarras::normalizar($fila['codigo'])] : [];

            foreach (self::extrasDe($fila) ?? [] as $extra) {
                $deLaFila[] = CodigoBarras::normalizar($extra);
            }

            foreach (array_unique(array_filter($deLaFila, static fn (string $c): bool => $c !== '')) as $codigo) {
                if (isset($vistos[$codigo])) {
                    throw CatalogoException::codigoRepetidoEnLaMatriz($codigo);
                }

                $vistos[$codigo] = true;
            }
        }
    }

    /**
     * Los otros códigos de la fila, o null si la fila no trae la lista.
     *
     * @param array<mixed> $fila
     *
     * @return list<string>|null
     */
    private static function extrasDe(array $fila): ?array
    {
        if (! is_array($fila['codigos_extra'] ?? null)) {
            return null;
        }

        return array_values(array_filter(
            array_map(static fn (mixed $c): string => is_scalar($c) ? (string) $c : '', $fila['codigos_extra']),
            static fn (string $c): bool => trim($c) !== '',
        ));
    }

    /**
     * @param array<string, mixed> $fila
     *
     * @return array<string, mixed>
     */
    private function datosDe(array $fila): array
    {
        $datos = [
            'precio_venta'        => $fila['precio_venta'] ?? '0.00',
            'costo'               => $fila['costo'] ?? '0',
            'tasa_isv'            => $fila['tasa_isv'] ?? config('honduras.impuestos.isv.tasa_general'),
            'controla_existencia' => (bool) ($fila['controla_existencia'] ?? false),
            'activo'              => (bool) ($fila['activo'] ?? true),
        ];

        // La ganancia de esta presentación (5-dic-2026). Solo si la fila la
        // trae: una matriz de antes no borra la que ya tenía.
        if (array_key_exists('ganancia', $fila)) {
            $datos['ganancia'] = is_numeric($fila['ganancia']) ? (string) $fila['ganancia'] : null;
        }

        // Si se vende y si se compra (14-dic-2026). Igual: solo si la fila lo trae.
        foreach (['se_vende', 'se_compra'] as $marca) {
            if (array_key_exists($marca, $fila)) {
                $datos[$marca] = (bool) $fila[$marca];
            }
        }

        // Un SKU vacío deja que el generador lo construya; uno escrito a mano
        // manda, porque la dueña puede estar copiando el de su proveedor.
        if (filled($fila['sku'] ?? null)) {
            $datos['sku'] = (string) $fila['sku'];
        }

        return $datos;
    }
}
