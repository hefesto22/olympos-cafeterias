<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Catalogo\ProductoNuevo;
use App\Domain\Catalogo\SaborNuevo;
use App\Domain\Exceptions\CatalogoException;
use App\Domain\ValueObjects\CodigoBarras;
use App\Models\Atributo;
use App\Models\AtributoValor;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\TipoProducto;
use App\Models\Unidad;
use App\Models\Variante;
use App\Support\Cantidad;
use App\Support\Dinero;
use App\Support\Negocio;
use App\Support\NombreDeProducto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DAR DE ALTA UN PRODUCTO CON LO BÁSICO (11-dic-2026).
 *
 * Mauricio: "¿no crees que es demasiado trabajo registrar todo uno por uno?".
 * Dos caminos llegan acá: el código que no existe escaneado en la entrada y
 * cada fila del Excel de la primera carga. Los dos dicen lo mismo —nombre,
 * categoría, ISV, si se vende por unidad o por libra, su caja o su quintal,
 * ganancia y precio— y salen igual que del formulario del producto.
 *
 * También los dos casos que el súper ya tiene (11-dic-2026): la malteada con
 * SABORES (cada sabor con su código, su existencia y su caja) y el COMBO de
 * productos distintos (el champú y el acondicionador), que no lleva
 * existencia propia y descuenta de lo que trae.
 *
 * No escribe variantes ni códigos por su cuenta: arma la matriz y la guarda
 * GuardarMatrizVariantesService, la misma puerta del formulario (§11); lo que
 * trae el combo lo guarda SurtidoService. Las presentaciones salen del tipo
 * que dice `alta_rapida` en config/pos.php: agregar otra forma de vender es
 * configuración, no código (§1.1).
 */
final class AltaDeProductoService
{
    /** @var array<string, array{tipo: int, unidad: int, base: int, empaques: array<string, int>, decimales: bool, sabor: ?int}>|null */
    private ?array $formas = null;

    public function __construct(
        private readonly GuardarMatrizVariantesService $matriz,
        private readonly CodigosDeBarraService $codigos,
        private readonly GenerarVariantesService $generador,
        private readonly SurtidoService $surtido,
    ) {}

    /**
     * Cómo se puede vender un producto nuevo en este negocio, ya resuelto en
     * ids: «Unidad» con sus empaques (Caja, Fardo…) y su atributo de sabor,
     * «Libra» con los suyos (Arroba, Quintal). Vacío si el negocio no lo
     * configura o falta su tipo.
     *
     * @return array<string, array{tipo: int, unidad: int, base: int, empaques: array<string, int>, decimales: bool, sabor: ?int}>
     */
    public function formas(): array
    {
        if ($this->formas !== null) {
            return $this->formas;
        }

        $formas = [];

        foreach (Negocio::actual()->altaRapida() as $nombre => $slug) {
            $tipo = TipoProducto::query()->where('slug', $slug)->where('activo', true)->first(['id']);
            $unidad = Unidad::query()->whereRaw('lower(nombre) = ?', [mb_strtolower($nombre)])->first(['id', 'permite_fraccion']);

            if (! $tipo instanceof TipoProducto || ! $unidad instanceof Unidad) {
                continue;
            }

            // La presentación: el atributo que genera variante y no es sabor.
            $atributo = Atributo::query()
                ->where('tipo_producto_id', $tipo->id)
                ->where('genera_variante', true)
                ->where('valores_libres', false)
                ->orderBy('orden')
                ->first(['id']);

            if (! $atributo instanceof Atributo) {
                continue;
            }

            $sabor = Atributo::query()
                ->where('tipo_producto_id', $tipo->id)
                ->where('genera_variante', true)
                ->where('valores_libres', true)
                ->value('id');

            $base = null;
            $empaques = [];

            foreach (AtributoValor::query()->where('atributo_id', $atributo->id)->orderBy('orden')->get(['id', 'valor']) as $valor) {
                if (mb_strtolower($valor->valor) === mb_strtolower($nombre)) {
                    $base = (int) $valor->id;
                } else {
                    $empaques[$valor->valor] = (int) $valor->id;
                }
            }

            if ($base !== null) {
                $formas[$nombre] = [
                    'tipo'      => (int) $tipo->id,
                    'unidad'    => (int) $unidad->id,
                    'base'      => $base,
                    'empaques'  => $empaques,
                    'decimales' => (bool) $unidad->permite_fraccion,
                    'sabor'     => is_numeric($sabor) ? (int) $sabor : null,
                ];
            }
        }

        return $this->formas = $formas;
    }

    /**
     * El tipo de producto de los combos de este negocio, o null si no tiene.
     */
    public function tipoDeCombo(): ?int
    {
        $id = TipoProducto::query()->where('es_surtido', true)->where('activo', true)->orderBy('id')->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * El precio con ISV que dan el costo (sin ISV, de la base) y la ganancia,
     * para la base y para su empaque. La misma cuenta del sugerido.
     *
     * @return array{precio: string, empaque: ?string}
     */
    public function sugeridos(string $costo, string $ganancia, string $tasaIsv, ?string $trae = null, ?string $gananciaEmpaque = null): array
    {
        return [
            'precio'  => PrecioSugeridoService::precioPara($costo, $ganancia, $tasaIsv),
            'empaque' => $trae !== null ? PrecioSugeridoService::precioPara(Dinero::multiplicar($costo, $trae), $gananciaEmpaque ?? $ganancia, $tasaIsv) : null,
        ];
    }

    /**
     * Lo que impide crear el producto, en palabras para corregirlo ahí
     * mismo, o null si se puede. No escribe nada: el Excel lo pregunta fila
     * por fila antes de importar.
     */
    public function problema(ProductoNuevo $datos): ?string
    {
        $nombre = self::nombreLimpio($datos->nombre);
        $forma = $this->formas()[$datos->seVendePor] ?? null;

        $comun = match (true) {
            $nombre === ''                                                                                                             => 'Falta el nombre.',
            $forma === null                                                                                                            => 'Se vende por '.$this->listaDeFormas().'.',
            NombreDeProducto::ocupado($nombre) !== null                                                                                => (string) NombreDeProducto::problema($nombre),
            ! Categoria::query()->whereKey($datos->categoriaId)->exists()                                                              => 'No existe esa categoría.',
            ! is_numeric($datos->tasaIsv) || Dinero::esNegativo($datos->tasaIsv) || Dinero::comparar($datos->tasaIsv, '1', 4) >= 0     => 'El ISV es 15 %, 18 % o exento.',
            $datos->ganancia !== null && (! is_numeric($datos->ganancia) || Dinero::esNegativo($datos->ganancia))                      => 'La ganancia va en porcentaje, sin signo menos.',
            $datos->gananciaEmpaque !== null && (! is_numeric($datos->gananciaEmpaque) || Dinero::esNegativo($datos->gananciaEmpaque)) => 'La ganancia del empaque va en porcentaje, sin signo menos.',
            default                                                                                                                    => null,
        };

        if ($comun !== null || $forma === null) {
            return $comun;
        }

        if ($datos->combo !== []) {
            return $this->problemaDeCombo($datos);
        }

        $problema = $this->problemaDeEmpaque($datos, $forma);

        if ($problema !== null) {
            return $problema;
        }

        if ($datos->sabores !== []) {
            return $this->problemaDeSabores($datos, $forma);
        }

        return $this->problemaDePrecioYCodigos($datos->precio, $datos->costo, $datos->codigo, $datos->empaque, $datos->precioEmpaque, $datos->codigoEmpaque, ...self::sinPrecio($datos));
    }

    /**
     * Qué puede quedar en L 0.00 (14-dic-2026): con ganancia, el precio lo pone
     * la primera entrada; el empaque que solo se compra no lleva precio.
     *
     * @return array{sinPrecio: bool, empaqueSinPrecio: bool}
     */
    private static function sinPrecio(ProductoNuevo $datos): array
    {
        return [
            'sinPrecio'        => $datos->ganancia !== null,
            'empaqueSinPrecio' => ! $datos->vendeEmpaque || $datos->ganancia !== null || $datos->gananciaEmpaque !== null,
        ];
    }

    /**
     * Crea el producto con su base y, si trae, su empaque enganchado; con
     * sabores, una base y un empaque por sabor; un combo, con lo que trae.
     * Todo o nada: si el código ya lo tiene otro, no queda nada a medias.
     */
    public function crear(ProductoNuevo $datos): Producto
    {
        $problema = $this->problema($datos);

        if ($problema !== null) {
            throw CatalogoException::altaInvalida($problema);
        }

        $forma = $this->formas()[$datos->seVendePor];
        $nombre = self::nombreLimpio($datos->nombre);
        $tasa = Dinero::redondear($datos->tasaIsv, 4);
        $combo = $datos->combo !== [];

        return DB::transaction(function () use ($datos, $forma, $nombre, $tasa, $combo): Producto {
            $producto = Producto::query()->create([
                'tipo_producto_id' => $combo ? $this->tipoDeCombo() : $forma['tipo'],
                'categoria_id'     => $datos->categoriaId,
                'unidad_id'        => $forma['unidad'],
                'nombre'           => $nombre,
                'slug'             => self::slugLibre($nombre),
                'activo'           => true,
                // D7: la tienda decide si lo nuevo sale en la vitrina.
                'publicar_en_catalogo' => (bool) Tienda::query()->value('catalogo_publicar_por_defecto'),
                'ganancia'             => $datos->ganancia !== null ? Dinero::redondear($datos->ganancia) : null,
            ]);

            if ($combo) {
                $this->matriz->guardar($producto, [self::fila([], $datos->codigo, $datos->precio, '0', $tasa, existencia: false)]);
                $this->surtido->guardarDeProducto($producto, array_map(
                    static fn (array $parte): array => ['componente_id' => $parte['variante_id'], 'cantidad' => $parte['cantidad'], 'medida' => $parte['medida'] ?? null],
                    $datos->combo,
                ));

                return $producto;
            }

            $sabores = $datos->sabores !== []
                ? $datos->sabores
                : [new SaborNuevo('', $datos->precio, $datos->costo, $datos->codigo, $datos->codigoEmpaque, $datos->precioEmpaque)];
            $filas = [];

            foreach ($sabores as $sabor) {
                $valores = $sabor->nombre === '' ? [] : [(int) $this->generador->valorLibre((int) $forma['sabor'], $sabor->nombre)];
                $costo = $sabor->costo !== null ? Dinero::redondear($sabor->costo, 4) : '0';
                $claveBase = Variante::construirClaveAtributos([$forma['base'], ...$valores]);

                // En qué llega (14-dic-2026): Entradas ofrece solo eso.
                $filas[] = [
                    ...self::fila([$forma['base'], ...$valores], $sabor->codigo, self::precioOCero($sabor->precio), $costo, $tasa),
                    'se_compra' => $datos->empaque === null || in_array($datos->compraPor, [null, 'base', 'las_dos'], true),
                ];

                if ($datos->empaque !== null) {
                    $trae = (string) Cantidad::leer((string) $datos->trae);

                    $filas[] = [
                        ...self::fila([(int) $this->empaqueDe($forma, $datos->empaque), ...$valores], $sabor->codigoEmpaque, $datos->vendeEmpaque ? self::precioOCero($sabor->precioEmpaque) : '0', Dinero::redondear(Dinero::multiplicar($costo, $trae), 4), $tasa),
                        'base'        => $claveBase,
                        'factor_base' => $trae,
                        'se_vende'    => $datos->vendeEmpaque,
                        'se_compra'   => in_array($datos->compraPor, [null, 'empaque', 'las_dos'], true),
                        // Su propia ganancia (14-dic-2026): la entrada le
                        // recalcula el precio con esa, no con la del producto.
                        ...($datos->gananciaEmpaque !== null ? ['ganancia' => Dinero::redondear($datos->gananciaEmpaque)] : []),
                    ];
                }
            }

            $this->matriz->guardar($producto, $filas);

            return $producto;
        });
    }

    /**
     * La base (la unidad o la libra) y el empaque, si tiene. Con sabores, los
     * del primero: para cada sabor, `basesPorSabor`.
     *
     * @return array{0: Variante, 1: ?Variante}
     */
    public function presentacionesDe(Producto $producto): array
    {
        $variantes = Variante::query()->where('producto_id', $producto->id)->where('activo', true)->orderBy('id')->get();
        /** @var Variante $base */
        $base = $variantes->first(static fn (Variante $v): bool => $v->variante_base_id === null);

        return [$base, $variantes->first(static fn (Variante $v): bool => $v->variante_base_id !== null)];
    }

    /**
     * Le agrega un empaque a un producto que ya existe (14-dic-2026): el
     * fardo de la Coca que llegó con su código de 14 dígitos y el producto
     * solo tenía la botella. Con sabores, el empaque es del sabor de esa
     * base. Todo o nada: si el código ya lo tiene otro, no queda nada.
     *
     * @param Variante $base La unidad (o la libra) donde cuenta la existencia
     * @param string $empaque «Fardo», «Caja»… de los de esa forma de vender
     * @param string $precio El del empaque, con ISV
     * @param ?string $ganancia La propia del empaque; null = la del producto
     * @param bool $seVende false = solo se compra: va sin precio
     * @param bool $seCompra Si Entradas lo ofrece (14-dic-2026)
     */
    public function agregarEmpaque(Variante $base, string $empaque, string $trae, ?string $codigo, string $precio, ?string $ganancia = null, bool $seVende = true, bool $seCompra = true): Variante
    {
        $producto = $base->producto;
        $forma = null;

        foreach ($this->formas() as $candidata) {
            if ($producto instanceof Producto && $candidata['tipo'] === (int) $producto->tipo_producto_id && $candidata['unidad'] === (int) $producto->unidad_id) {
                $forma = $candidata;
            }
        }

        $empaqueId = $forma !== null ? $this->empaqueDe($forma, $empaque) : null;
        $trae = Cantidad::leer($trae);
        $codigo = self::codigo($codigo);

        $problema = match (true) {
            ! $producto instanceof Producto || $base->variante_base_id !== null                                                                 => 'Elegí la unidad del producto, no un empaque.',
            $forma === null                                                                                                                     => "«{$producto->nombre}» no lleva empaques: agregáselo en Catálogo → Productos.",
            $empaqueId === null                                                                                                                 => 'Los empaques son '.implode(', ', array_keys($forma['empaques'])).'.',
            $trae === null || Dinero::comparar($trae, '1', Cantidad::ESCALA) <= 0 || (! $forma['decimales'] && Cantidad::tieneDecimales($trae)) => "Decí cuántas trae {$empaque}: un número entero mayor que 1.",
            $seVende && ! self::precioValido($precio, $ganancia !== null || $producto->ganancia !== null)                                       => "Falta el precio de {$empaque}.",
            $ganancia !== null && (! is_numeric($ganancia) || Dinero::esNegativo($ganancia))                                                    => 'La ganancia va en porcentaje, sin signo menos.',
            $codigo !== null && ($conflicto = $this->codigos->conflicto($codigo, null)) !== null                                                => $conflicto,
            default                                                                                                                             => null,
        };

        if ($problema !== null || $forma === null || $empaqueId === null || $trae === null || ! $producto instanceof Producto) {
            throw CatalogoException::altaInvalida($problema ?? 'Revisá el empaque.');
        }

        // El sabor de la base va también en el empaque: «VAINILLA · CAJA».
        $sabores = $base->valores()->whereHas('atributo', fn ($q) => $q->where('valores_libres', true))->pluck('atributo_valores.id')->map(intval(...))->all();
        $clave = Variante::construirClaveAtributos([$empaqueId, ...$sabores]);

        if (Variante::query()->where('producto_id', $producto->id)->where('clave_atributos', $clave)->where('activo', true)->exists()) {
            throw CatalogoException::altaInvalida("«{$producto->nombre}» ya tiene {$empaque}: elegilo para ponerle el código.");
        }

        return DB::transaction(function () use ($producto, $base, $empaqueId, $sabores, $trae, $codigo, $precio, $ganancia, $seVende, $seCompra): Variante {
            $datos = [
                'precio_venta'        => $seVende ? Dinero::redondear(self::precioOCero($precio)) : '0.00',
                'se_vende'            => $seVende,
                'se_compra'           => $seCompra,
                'costo'               => Dinero::redondear(Dinero::multiplicar($base->costo, $trae), 4),
                'tasa_isv'            => $base->tasa_isv,
                'controla_existencia' => true,
                'activo'              => true,
                'ganancia'            => $ganancia !== null ? Dinero::redondear($ganancia) : null,
            ];

            /** @var Variante $empaque */
            $empaque = $this->generador->paraProducto($producto, array_map(static fn (int $id): array => [$id], [$empaqueId, ...$sabores]), $datos)->firstOrFail();

            if ($codigo !== null) {
                $this->codigos->asignarPrincipal($empaque, $codigo);
            }

            $this->generador->enlazarPresentacion($empaque->refresh(), $base->refresh(), $trae);

            return $empaque->refresh();
        });
    }

    /**
     * La unidad de cada sabor, por el sabor en minúsculas: donde entra su
     * existencia.
     *
     * @return array<string, Variante>
     */
    public function basesPorSabor(Producto $producto): array
    {
        $salida = [];

        $bases = Variante::query()
            ->where('producto_id', $producto->id)
            ->whereNull('variante_base_id')
            ->where('activo', true)
            ->with('valores.atributo:id,valores_libres')
            ->get();

        foreach ($bases as $base) {
            foreach ($base->valores as $valor) {
                if ($valor->atributo instanceof Atributo && $valor->atributo->valores_libres) {
                    $salida[mb_strtolower($valor->valor)] = $base;
                }
            }
        }

        return $salida;
    }

    /**
     * «Unidad o Libra»: para los mensajes.
     */
    public function listaDeFormas(): string
    {
        $nombres = array_keys($this->formas());

        if (count($nombres) < 2) {
            return implode('', $nombres);
        }

        $ultima = array_pop($nombres);

        return implode(', ', $nombres).' o '.$ultima;
    }

    /**
     * El nombre de la presentación como está en el catálogo, sin importar
     * cómo se escribió: «FARDO» → «Fardo». Null si no es de esa forma.
     *
     * @param array{empaques: array<string, int>} $forma
     */
    public function empaqueDe(array $forma, string $nombre): ?int
    {
        foreach ($forma['empaques'] as $valor => $id) {
            if (mb_strtolower((string) $valor) === mb_strtolower(trim($nombre))) {
                return $id;
            }
        }

        return null;
    }

    public static function nombreLimpio(string $nombre): string
    {
        return NombreDeProducto::limpio($nombre);
    }

    /**
     * ¿Ya hay un producto con ese nombre? Sin importar mayúsculas ni tildes
     * (6 y 14-dic-2026): ver `NombreDeProducto`.
     */
    public static function nombreOcupado(string $nombre): bool
    {
        return NombreDeProducto::ocupado($nombre) !== null;
    }

    // ── Lo que se revisa ─────────────────────────────────────────────────

    /**
     * @param array{empaques: array<string, int>, decimales: bool} $forma
     */
    private function problemaDeEmpaque(ProductoNuevo $datos, array $forma): ?string
    {
        if ($datos->empaque === null) {
            return null;
        }

        if ($this->empaqueDe($forma, $datos->empaque) === null) {
            return "«{$datos->empaque}» no es una presentación de {$datos->seVendePor}: ".implode(', ', array_keys($forma['empaques'])).'.';
        }

        $trae = Cantidad::leer((string) $datos->trae);

        if ($trae === null || Dinero::comparar($trae, '1', Cantidad::ESCALA) <= 0) {
            return "Decí cuántas trae {$datos->empaque}: más de una.";
        }

        if (! $forma['decimales'] && Cantidad::tieneDecimales($trae)) {
            return "{$datos->empaque} trae unidades enteras.";
        }

        return null;
    }

    /**
     * @param array{sabor: ?int} $forma
     */
    private function problemaDeSabores(ProductoNuevo $datos, array $forma): ?string
    {
        if ($forma['sabor'] === null) {
            return "Lo que se vende por {$datos->seVendePor} no lleva sabores.";
        }

        $vistos = [];
        $codigos = [];

        foreach ($datos->sabores as $sabor) {
            $nombre = NombreDeProducto::clave($sabor->nombre);

            if ($nombre === '') {
                return 'Falta el nombre de un sabor.';
            }

            if (isset($vistos[$nombre])) {
                return "El sabor «{$sabor->nombre}» está dos veces.";
            }

            $vistos[$nombre] = true;

            // La unidad y su caja pueden compartir código; dos sabores, no.
            foreach (array_unique(array_filter([self::codigo($sabor->codigo), self::codigo($sabor->codigoEmpaque)])) as $codigo) {
                if (isset($codigos[$codigo])) {
                    return "El código {$codigo} está en dos sabores.";
                }

                $codigos[$codigo] = true;
            }

            $problema = $this->problemaDePrecioYCodigos($sabor->precio, $sabor->costo, $sabor->codigo, $datos->empaque, $sabor->precioEmpaque, $sabor->codigoEmpaque, ...self::sinPrecio($datos));

            if ($problema !== null) {
                return "{$sabor->nombre}: {$problema}";
            }
        }

        return null;
    }

    private function problemaDePrecioYCodigos(string $precio, ?string $costo, ?string $codigo, ?string $empaque, ?string $precioEmpaque, ?string $codigoEmpaque, bool $sinPrecio = false, bool $empaqueSinPrecio = false): ?string
    {
        if (! self::precioValido($precio, $sinPrecio)) {
            return 'Falta el precio de venta.';
        }

        if ($costo !== null && (! is_numeric($costo) || Dinero::esNegativo($costo))) {
            return 'El costo va en lempiras, sin signo menos.';
        }

        $codigo = self::codigo($codigo);

        if ($codigo !== null && ($conflicto = $this->codigos->conflicto($codigo, null)) !== null) {
            return $conflicto;
        }

        if ($empaque === null) {
            return null;
        }

        if (! self::precioValido($precioEmpaque, $empaqueSinPrecio)) {
            return "Falta el precio de {$empaque}.";
        }

        $codigoEmpaque = self::codigo($codigoEmpaque);

        if ($codigoEmpaque !== null && $codigoEmpaque !== $codigo && ($conflicto = $this->codigos->conflicto($codigoEmpaque, null)) !== null) {
            return $conflicto;
        }

        return null;
    }

    private function problemaDeCombo(ProductoNuevo $datos): ?string
    {
        if ($this->tipoDeCombo() === null) {
            return 'Este negocio no tiene el tipo de producto «Combo».';
        }

        if ($datos->empaque !== null || $datos->sabores !== []) {
            return 'Un combo no lleva presentación ni sabores: descuenta de lo que trae.';
        }

        foreach ($datos->combo as $parte) {
            $variante = Variante::query()->with('producto:id,nombre')->find($parte['variante_id']);

            if (! $variante instanceof Variante || ! $variante->activo) {
                return 'Uno de los productos del combo no existe.';
            }

            if (! $variante->controla_existencia || $variante->variante_base_id !== null || $variante->esSurtida()) {
                return "«{$variante->producto->nombre}» no puede ir en un combo: tiene que ser un producto suelto con existencia.";
            }

            if (Cantidad::leer($parte['cantidad']) === null) {
                return 'Cada producto del combo tiene que traer más de cero.';
            }
        }

        return $this->problemaDePrecioYCodigos($datos->precio, null, $datos->codigo, null, null, null);
    }

    // ── Piezas ───────────────────────────────────────────────────────────

    /** Mayor que cero; o vacío/cero si puede quedar sin precio. */
    private static function precioValido(?string $precio, bool $puedeFaltar): bool
    {
        if ($puedeFaltar && ($precio === null || $precio === '' || (is_numeric($precio) && Dinero::esCero($precio)))) {
            return true;
        }

        return is_numeric($precio) && Dinero::comparar($precio, '0') > 0;
    }

    /**
     * Una fila de la matriz para GuardarMatrizVariantesService.
     *
     * @param list<int> $valores
     *
     * @return array<string, mixed>
     */
    private static function fila(array $valores, ?string $codigo, string $precio, string $costo, string $tasa, bool $existencia = true): array
    {
        return [
            'clave'               => Variante::construirClaveAtributos($valores),
            'valores'             => $valores,
            'codigo'              => self::codigo($codigo) ?? '',
            'base'                => null,
            'factor_base'         => '1',
            'precio_venta'        => Dinero::redondear($precio),
            'costo'               => $costo,
            'tasa_isv'            => $tasa,
            'controla_existencia' => $existencia,
            'activo'              => true,
        ];
    }

    private static function precioOCero(?string $precio): string
    {
        return is_numeric($precio) ? $precio : '0';
    }

    private static function codigo(?string $codigo): ?string
    {
        $normalizado = CodigoBarras::normalizar((string) $codigo);

        return $normalizado === '' ? null : $normalizado;
    }

    private static function slugLibre(string $nombre): string
    {
        $slug = Str::slug($nombre) ?: 'producto';

        while (Producto::query()->withTrashed()->where('slug', $slug)->exists()) {
            $slug = Str::slug($nombre).'-'.Str::lower(Str::random(4));
        }

        return $slug;
    }
}
