<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Domain\Catalogo\ProductoNuevo;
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
 * No escribe variantes ni códigos por su cuenta: arma la matriz y la guarda
 * GuardarMatrizVariantesService, la misma puerta del formulario (§11). Las
 * presentaciones salen del tipo que dice `alta_rapida` en config/pos.php:
 * agregar otra forma de vender es configuración, no código (§1.1).
 */
final class AltaDeProductoService
{
    /** @var array<string, array{tipo: int, unidad: int, base: int, empaques: array<string, int>, decimales: bool}>|null */
    private ?array $formas = null;

    public function __construct(
        private readonly GuardarMatrizVariantesService $matriz,
        private readonly CodigosDeBarraService $codigos,
    ) {}

    /**
     * Cómo se puede vender un producto nuevo en este negocio, ya resuelto en
     * ids: «Unidad» con sus empaques (Caja, Fardo…), «Libra» con los suyos
     * (Arroba, Quintal). Vacío si el negocio no lo configura o falta su tipo.
     *
     * @return array<string, array{tipo: int, unidad: int, base: int, empaques: array<string, int>, decimales: bool}>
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
                ];
            }
        }

        return $this->formas = $formas;
    }

    /**
     * El precio con ISV que dan el costo (sin ISV, de la base) y la ganancia,
     * para la base y para su empaque. La misma cuenta del sugerido.
     *
     * @return array{precio: string, empaque: ?string}
     */
    public function sugeridos(string $costo, string $ganancia, string $tasaIsv, ?string $trae = null): array
    {
        return [
            'precio'  => PrecioSugeridoService::precioPara($costo, $ganancia, $tasaIsv),
            'empaque' => $trae !== null ? PrecioSugeridoService::precioPara(Dinero::multiplicar($costo, $trae), $ganancia, $tasaIsv) : null,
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

        if ($nombre === '') {
            return 'Falta el nombre.';
        }

        if ($forma === null) {
            return 'Se vende por '.$this->listaDeFormas().'.';
        }

        if (self::nombreOcupado($nombre)) {
            return "Ya hay un producto que se llama «{$nombre}».";
        }

        if (! Categoria::query()->whereKey($datos->categoriaId)->exists()) {
            return 'No existe esa categoría.';
        }

        if (! is_numeric($datos->tasaIsv) || Dinero::esNegativo($datos->tasaIsv) || Dinero::comparar($datos->tasaIsv, '1', 4) >= 0) {
            return 'El ISV es 15 %, 18 % o exento.';
        }

        if ($datos->ganancia !== null && (! is_numeric($datos->ganancia) || Dinero::esNegativo($datos->ganancia))) {
            return 'La ganancia va en porcentaje, sin signo menos.';
        }

        if (! is_numeric($datos->precio) || Dinero::comparar($datos->precio, '0') <= 0) {
            return 'Falta el precio de venta.';
        }

        if ($datos->costo !== null && (! is_numeric($datos->costo) || Dinero::esNegativo($datos->costo))) {
            return 'El costo va en lempiras, sin signo menos.';
        }

        $codigo = self::codigo($datos->codigo);

        if ($codigo !== null && ($conflicto = $this->codigos->conflicto($codigo, null)) !== null) {
            return $conflicto;
        }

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

        if (! is_numeric($datos->precioEmpaque) || Dinero::comparar($datos->precioEmpaque, '0') <= 0) {
            return "Falta el precio de {$datos->empaque}.";
        }

        $codigoEmpaque = self::codigo($datos->codigoEmpaque);

        if ($codigoEmpaque !== null && $codigoEmpaque !== $codigo && ($conflicto = $this->codigos->conflicto($codigoEmpaque, null)) !== null) {
            return $conflicto;
        }

        return null;
    }

    /**
     * Crea el producto con su base y, si trae, su empaque enganchado. Todo o
     * nada: si el código ya lo tiene otro, no queda el producto a medias.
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
        $costo = $datos->costo !== null ? Dinero::redondear($datos->costo, 4) : '0';
        $claveBase = Variante::construirClaveAtributos([$forma['base']]);

        $filas = [[
            'clave'               => $claveBase,
            'valores'             => [$forma['base']],
            'codigo'              => self::codigo($datos->codigo) ?? '',
            'base'                => null,
            'factor_base'         => '1',
            'precio_venta'        => Dinero::redondear($datos->precio),
            'costo'               => $costo,
            'tasa_isv'            => $tasa,
            'controla_existencia' => true,
            'activo'              => true,
        ]];

        if ($datos->empaque !== null) {
            $valor = (int) $this->empaqueDe($forma, $datos->empaque);
            $trae = (string) Cantidad::leer((string) $datos->trae);

            $filas[] = [
                'clave'               => Variante::construirClaveAtributos([$valor]),
                'valores'             => [$valor],
                'codigo'              => self::codigo($datos->codigoEmpaque) ?? '',
                'base'                => $claveBase,
                'factor_base'         => $trae,
                'precio_venta'        => Dinero::redondear((string) $datos->precioEmpaque),
                'costo'               => Dinero::redondear(Dinero::multiplicar($costo, $trae), 4),
                'tasa_isv'            => $tasa,
                'controla_existencia' => true,
                'activo'              => true,
            ];
        }

        return DB::transaction(function () use ($datos, $forma, $nombre, $filas): Producto {
            $producto = Producto::query()->create([
                'tipo_producto_id' => $forma['tipo'],
                'categoria_id'     => $datos->categoriaId,
                'unidad_id'        => $forma['unidad'],
                'nombre'           => $nombre,
                'slug'             => self::slugLibre($nombre),
                'activo'           => true,
                // D7: la tienda decide si lo nuevo sale en la vitrina.
                'publicar_en_catalogo' => (bool) Tienda::query()->value('catalogo_publicar_por_defecto'),
                'ganancia'             => $datos->ganancia !== null ? Dinero::redondear($datos->ganancia) : null,
            ]);

            $this->matriz->guardar($producto, $filas);

            return $producto;
        });
    }

    /**
     * La base (la unidad o la libra) y el empaque, si tiene.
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
        return trim((string) preg_replace('/\s+/u', ' ', $nombre));
    }

    /**
     * ¿Ya hay un producto con ese nombre? Sin importar mayúsculas: en el súper
     * todo se guarda en mayúsculas (6-dic-2026).
     */
    public static function nombreOcupado(string $nombre): bool
    {
        return Producto::query()->whereRaw('lower(nombre) = ?', [mb_strtolower(self::nombreLimpio($nombre))])->exists();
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
