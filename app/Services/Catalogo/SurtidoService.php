<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Exceptions\CatalogoException;
use App\Domain\ValueObjects\CodigoBarras;
use App\Models\CodigoBarra;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\Variante;
use App\Models\VarianteComponente;
use App\Support\BuscarPorPalabras;
use App\Support\Cantidad;
use App\Support\Dinero;
use Illuminate\Support\Facades\DB;

/**
 * CAJAS SURTIDAS (6-dic-2026). Única puerta que escribe lo que trae una caja.
 *
 * Mauricio: "una caja trae un código de barras y esa caja trae 3
 * presentaciones, cada una con su código distinto: vainilla, chocolate y
 * fresa". Decisiones:
 *
 *   · Inventario POR SABOR: la caja no tiene existencia propia. Venderla
 *     descuenta de cada sabor (CobrarVentaService).
 *   · El reparto (8/8/8) es una propuesta: al recibir, la entrada abre la
 *     caja en sus sabores y se corrige si vino distinto (CreateEntrada).
 *   · Solo puede traer productos que llevan existencia, y nunca otra caja
 *     surtida: una caja adentro de otra no se descuenta de nada.
 */
final class SurtidoService
{
    public function __construct(
        private readonly GenerarVariantesService $generador,
        private readonly CodigosDeBarraService $codigos,
    ) {}

    /**
     * La caja surtida DENTRO de un producto con sabores (6-dic-2026): «Malteada»
     * con Vainilla, Chocolate y Fresa adentro, y su caja de 8 · 8 · 8 con su
     * código y su precio. Lo que trae se escribe por sabor y sale de la
     * unidad de cada uno (la variante del sabor que lleva la existencia).
     *
     * Apagada, la caja se desactiva: puede tener ventas colgando.
     *
     * @param array<int|string, mixed> $trae cuántas por sabor: [id del sabor => '8']
     */
    public function guardarCajaDelProducto(Producto $producto, bool $activa, ?string $codigo, ?string $precio, array $trae): void
    {
        $existente = Variante::query()
            ->where('producto_id', $producto->id)
            ->where('clave_atributos', Variante::CLAVE_SURTIDA)
            ->first();

        if (! $activa) {
            $existente?->update(['activo' => false]);

            return;
        }

        $filas = [];

        foreach ($trae as $saborId => $cantidad) {
            if (! is_numeric($saborId) || ! is_numeric($cantidad) || Dinero::comparar((string) $cantidad, '0', Cantidad::ESCALA) <= 0) {
                continue;
            }

            $unidad = Variante::query()
                ->where('producto_id', $producto->id)
                ->whereNull('variante_base_id')
                ->where('activo', true)
                ->where('controla_existencia', true)
                ->whereHas('valores', fn ($q) => $q->whereKey((int) $saborId))
                ->orderBy('id')
                ->value('id');

            if (is_numeric($unidad)) {
                $filas[] = ['componente_id' => (int) $unidad, 'cantidad' => (string) $cantidad];
            }
        }

        if ($filas === []) {
            throw CatalogoException::surtidaInvalida('decí cuántas trae de al menos un sabor.');
        }

        $tasa = Variante::query()
            ->where('producto_id', $producto->id)
            ->whereKey($filas[0]['componente_id'])
            ->value('tasa_isv');

        $caja = $this->generador->surtidaDe($producto, [
            'precio_venta' => is_numeric($precio) ? Dinero::redondear($precio) : '0.00',
            // Sin precio, solo se compra: no sale en caja (14-dic-2026).
            'se_vende' => is_numeric($precio) && Dinero::comparar($precio, '0') > 0,
            'costo'    => $this->costoDe($filas),
            'tasa_isv' => $tasa ?? config('honduras.impuestos.isv.tasa_general'),
            'activo'   => true,
        ]);

        $this->codigos->asignarPrincipal($caja, $codigo);
        $this->guardar($caja, $filas);
    }

    /**
     * Reescribe lo que trae la caja. Es configuración, no histórico: lo que
     * salió en cada venta ya quedó congelado en la línea.
     *
     * @param array<int|string, mixed> $filas [['componente_id' => 12, 'cantidad' => '8'], …]
     */
    public function guardar(Variante $surtida, array $filas): void
    {
        $contenido = $this->leer($filas);

        if ($contenido === []) {
            throw CatalogoException::surtidaInvalida('decí qué trae (al menos un producto).');
        }

        if ($surtida->variante_base_id !== null) {
            throw CatalogoException::surtidaInvalida('una presentación de otro producto no puede ser caja surtida.');
        }

        $componentes = Variante::query()
            ->withTrashed()
            ->with(['producto:id,nombre', 'componentes'])
            ->findMany(array_keys($contenido))
            ->keyBy('id');

        foreach (array_keys($contenido) as $id) {
            $componente = $componentes->get($id);

            $razon = match (true) {
                ! $componente instanceof Variante      => 'uno de los productos ya no existe.',
                $componente->id === $surtida->id       => 'no puede traerse a sí misma.',
                $componente->trashed()                 => "«{$componente->producto->nombre}» está borrado.",
                $componente->variante_base_id !== null => "«{$componente->producto->nombre}» es una presentación: elegí el producto suelto.",
                $componente->esSurtida()               => "«{$componente->producto->nombre}» también es una caja surtida.",
                ! $componente->controla_existencia     => "«{$componente->producto->nombre}» no lleva inventario: no habría de dónde descontar.",
                default                                => null,
            };

            if ($razon !== null) {
                throw CatalogoException::surtidaInvalida($razon);
            }
        }

        $medidas = $this->medidas($filas);

        DB::transaction(function () use ($surtida, $contenido, $medidas): void {
            VarianteComponente::query()->where('variante_id', $surtida->id)->delete();

            foreach ($contenido as $componenteId => $cantidad) {
                VarianteComponente::query()->create([
                    'variante_id'   => $surtida->id,
                    'componente_id' => $componenteId,
                    'cantidad'      => $cantidad,
                    'medida'        => $medidas[$componenteId] ?? null,
                ]);
            }

            // La caja no lleva existencia propia: sale de lo que trae.
            if ($surtida->controla_existencia) {
                $surtida->update(['controla_existencia' => false]);
            }
        });
    }

    /**
     * Desde el formulario de producto: la caja es su presentación principal
     * (un producto de tipo «Caja surtida» tiene una sola).
     *
     * @param array<int|string, mixed> $filas
     */
    public function guardarDeProducto(Producto $producto, array $filas): void
    {
        $surtida = $producto->variantes()
            ->whereNull('variante_base_id')
            ->orderByDesc('activo')
            ->orderBy('id')
            ->first();

        if (! $surtida instanceof Variante) {
            throw CatalogoException::surtidaInvalida('ponele precio a la caja.');
        }

        $this->guardar($surtida, $filas);
    }

    /**
     * El tamaño de cada uno (ml o g), si se escribió (14-dic-2026): con el de
     * todos, el costo del combo se reparte por tamaño.
     *
     * @param array<int|string, mixed> $filas
     *
     * @return array<int, string>
     */
    public function medidas(array $filas): array
    {
        $medidas = [];

        foreach ($filas as $fila) {
            if (! is_array($fila) || ! is_numeric($fila['componente_id'] ?? null)) {
                continue;
            }

            $medida = Cantidad::leer(is_scalar($fila['medida'] ?? null) ? (string) $fila['medida'] : '');

            if ($medida !== null) {
                $medidas[(int) $fila['componente_id']] ??= $medida;
            }
        }

        return $medidas;
    }

    /**
     * Las filas del formulario, limpias: componente => cantidad. Las vacías
     * se ignoran; el mismo producto dos veces se suma.
     *
     * @param array<int|string, mixed> $filas
     *
     * @return array<int, string>
     */
    public function leer(array $filas): array
    {
        $contenido = [];

        foreach ($filas as $fila) {
            if (! is_array($fila) || ! is_numeric($fila['componente_id'] ?? null)) {
                continue;
            }

            $cantidad = Cantidad::leer(is_scalar($fila['cantidad'] ?? null) ? (string) $fila['cantidad'] : '');

            if ($cantidad === null) {
                throw CatalogoException::surtidaInvalida('cada producto tiene que traer más de cero.');
            }

            $id = (int) $fila['componente_id'];
            $contenido[$id] = Dinero::redondear(Dinero::sumar($contenido[$id] ?? '0', $cantidad), Cantidad::ESCALA);
        }

        return $contenido;
    }

    /**
     * Lo que cuesta la caja con lo que trae: cada producto a su costo de hoy.
     *
     * @param array<int|string, mixed> $filas
     */
    public function costoDe(array $filas, ?Tienda $tienda = null): string
    {
        $contenido = $this->leerSinErrores($filas);

        if ($contenido === []) {
            return '0';
        }

        $costos = $this->costosVigentes(array_keys($contenido), $tienda);
        $total = '0';

        foreach ($contenido as $id => $cantidad) {
            $total = Dinero::sumar($total, Dinero::multiplicar($costos[$id] ?? '0', $cantidad));
        }

        return Dinero::redondear($total, 4);
    }

    /**
     * La caja surtida de 24 con tres sabores: 8 · 8 · 8 (6-dic-2026). Lo que
     * no reparte parejo va a los primeros: 25 con tres sabores es 9 · 8 · 8.
     * Es lo normal que trae; al recibirla se corrige con lo que vino.
     *
     * @param list<int> $sabores los ids de los sabores, en su orden
     *
     * @return array<int, string> [sabor => cuántas]
     */
    public function repartir(string $total, array $sabores): array
    {
        if ($sabores === [] || ! is_numeric($total) || Dinero::comparar($total, '0', Cantidad::ESCALA) <= 0) {
            return [];
        }

        $cuantos = (string) count($sabores);
        $entero = bcdiv($total, '1', 0);
        // Lo que no es entero (raro en una caja) va al primero.
        $suelto = bcsub($total, $entero, Cantidad::ESCALA);
        $parejo = bcdiv($entero, $cuantos, 0);
        $sobran = (int) bcsub($entero, bcmul($parejo, $cuantos, 0), 0);
        $reparto = [];

        foreach ($sabores as $i => $sabor) {
            $cantidad = $i < $sobran ? bcadd($parejo, '1', 0) : $parejo;
            $reparto[$sabor] = Cantidad::formatear($i === 0 ? bcadd($cantidad, $suelto, Cantidad::ESCALA) : $cantidad);
        }

        return $reparto;
    }

    /**
     * El costo de hoy de cada producto: el promedio del inventario si ya
     * entró mercadería; si no, el costo inicial que se escribió.
     *
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    public function costosVigentes(array $ids, ?Tienda $tienda = null): array
    {
        if ($ids === []) {
            return [];
        }

        $tiendaId = $tienda instanceof Tienda ? $tienda->id : Tienda::query()->activas()->orderBy('id')->value('id');

        $promedios = is_numeric($tiendaId)
            ? Existencia::query()
                ->where('tienda_id', (int) $tiendaId)
                ->whereIn('variante_id', $ids)
                ->where('costo_promedio', '>', 0)
                ->pluck('costo_promedio', 'variante_id')
                ->all()
            : [];

        $costos = [];

        foreach (Variante::query()->withTrashed()->whereIn('id', $ids)->pluck('costo', 'id') as $id => $costo) {
            $costos[(int) $id] = (string) ($promedios[$id] ?? $costo ?? '0');
        }

        return $costos;
    }

    /**
     * Cómo se abre la caja al recibirla: cuántas de cada producto por
     * `$cajas` cajas. Es la propuesta; la entrada deja corregirla.
     *
     * @return list<array{variante_id: int, cantidad: string}>
     */
    public function abrir(Variante $surtida, string $cajas): array
    {
        $lineas = [];

        foreach ($surtida->componentes()->with('componente:id')->get() as $componente) {
            $lineas[] = [
                'variante_id' => $componente->componente_id,
                'cantidad'    => Dinero::redondear(Dinero::multiplicar($componente->cantidad, $cajas), Cantidad::ESCALA),
            ];
        }

        return $lineas;
    }

    /**
     * Para el buscador de «Qué trae»: productos sueltos que llevan
     * inventario, por nombre o por su código escaneado. Nunca otra caja
     * surtida ni una presentación (el fardo ya es «24 de la unidad»).
     *
     * @return array<int, string>
     */
    public function opciones(string $texto, int $limite = 20): array
    {
        $texto = trim($texto);

        if ($texto === '') {
            return [];
        }

        $porCodigo = CodigoBarra::query()
            ->where('codigo', CodigoBarras::normalizar($texto))
            ->value('variante_id');

        $consulta = Variante::query()
            ->select('variantes.id')
            ->join('productos', 'productos.id', '=', 'variantes.producto_id')
            ->where('variantes.activo', true)
            ->where('variantes.controla_existencia', true)
            ->whereNull('variantes.variante_base_id')
            ->whereNull('productos.deleted_at')
            ->whereDoesntHave('componentes')
            ->where(function ($q) use ($texto, $porCodigo): void {
                $q->where(function ($todas) use ($texto): void {
                    BuscarPorPalabras::aplicar($todas, ['productos.nombre', 'variantes.nombre_variante', 'variantes.sku'], $texto);
                });

                if (is_numeric($porCodigo)) {
                    $q->orWhere('variantes.id', (int) $porCodigo);
                }
            })
            ->orderBy('productos.nombre')
            ->limit($limite);

        $ids = $consulta->pluck('variantes.id')->map(static fn (mixed $id): int => (int) $id)->all();

        return $this->etiquetas($ids);
    }

    /**
     * «Malteada Vainilla» o «Frijol rojo · Libra».
     *
     * @param array<int, int> $ids
     *
     * @return array<int, string>
     */
    public function etiquetas(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $variantes = Variante::query()
            ->withTrashed()
            ->with('producto:id,nombre')
            ->whereIn('id', $ids)
            ->get(['id', 'producto_id', 'nombre_variante'])
            ->keyBy('id');

        $etiquetas = [];

        foreach ($ids as $id) {
            $variante = $variantes->get($id);

            if ($variante instanceof Variante) {
                $presentacion = trim((string) $variante->nombre_variante);
                $etiquetas[$id] = $variante->producto->nombre.($presentacion !== '' ? ' · '.$presentacion : '');
            }
        }

        return $etiquetas;
    }

    /**
     * @param array<int|string, mixed> $filas
     *
     * @return array<int, string>
     */
    private function leerSinErrores(array $filas): array
    {
        try {
            return $this->leer($filas);
        } catch (CatalogoException) {
            return [];
        }
    }
}
