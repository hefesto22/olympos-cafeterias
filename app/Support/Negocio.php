<?php

declare(strict_types=1);

namespace App\Support;

use App\Domain\Exceptions\NegocioException;
use App\Enums\ModoVenta;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * El tipo de negocio de esta instalación (config/pos.php).
 *
 * ── La regla de uso ──────────────────────────────────────────────────────
 * El código pregunta por CAPACIDADES, nunca por el rubro (§1.1):
 *
 *     Negocio::actual()->usa('inventario')        ✔
 *     Negocio::actual()->clave() === 'abarroteria' ✘
 *
 * La segunda forma obliga a tocar código el día que entre la perfumería, que
 * también lleva inventario. La primera no.
 *
 * ── Sin memoria estática ─────────────────────────────────────────────────
 * Lee config() en cada llamada. Es barato, y un valor guardado en una
 * propiedad estática queda viejo entre tests que cambian el negocio (§9.C8).
 */
final class Negocio
{
    /**
     * @param array<string, mixed> $definicion
     */
    private function __construct(
        private readonly string $clave,
        private readonly array $definicion,
    ) {}

    /**
     * El negocio de esta instalación: el que se eligió en el panel y, si
     * nadie eligió ninguno todavía, el de `POS_NEGOCIO` en el `.env`.
     */
    public static function actual(): self
    {
        return self::de(app(NegocioGuardado::class)->clave() ?? (string) config('pos.negocio'));
    }

    public static function de(string $clave): self
    {
        $definicion = config("pos.negocios.{$clave}");

        if (! is_array($definicion)) {
            throw NegocioException::desconocido($clave, self::disponibles());
        }

        /** @var array<string, mixed> $definicion */
        return new self($clave, $definicion);
    }

    /**
     * @return array<int, string>
     */
    public static function disponibles(): array
    {
        $negocios = config('pos.negocios', []);

        return is_array($negocios) ? array_map('strval', array_keys($negocios)) : [];
    }

    public function clave(): string
    {
        return $this->clave;
    }

    public function nombre(): string
    {
        return $this->cadena('nombre');
    }

    /** Una línea para la tarjeta del panel: qué hace distinto este negocio. */
    public function descripcion(): string
    {
        return $this->cadena('descripcion');
    }

    /** Heroicon de la tarjeta del panel. */
    public function icono(): string
    {
        return $this->cadena('icono') !== '' ? $this->cadena('icono') : 'heroicon-o-building-storefront';
    }

    /**
     * El seeder que siembra el andamio del rubro (§1.1).
     *
     * @return class-string<Seeder>
     */
    public function perfil(): string
    {
        /** @var class-string<Seeder> $perfil */
        $perfil = $this->cadena('perfil');

        return $perfil;
    }

    /**
     * Valores con los que arranca una tienda de este negocio.
     *
     * @return array<string, bool|string>
     */
    public function presetTienda(): array
    {
        $preset = $this->definicion['tienda'] ?? [];

        if (! is_array($preset)) {
            return [];
        }

        $salida = [];

        foreach ($preset as $columna => $valor) {
            $salida[(string) $columna] = is_bool($valor) ? $valor : (string) $valor;
        }

        return $salida;
    }

    /**
     * Un valor del preset de tienda, para los defaults del formulario.
     */
    public function presetDe(string $columna, bool|string $porDefecto): bool|string
    {
        return $this->presetTienda()[$columna] ?? $porDefecto;
    }

    public function modoVentaPorDefecto(): ModoVenta
    {
        return ModoVenta::tryFrom((string) $this->presetDe('modo_venta', ModoVenta::Menu->value)) ?? ModoVenta::Menu;
    }

    /**
     * Con qué valor nace `controla_existencia` en una variante nueva.
     *
     * Es el default del FORMULARIO, no una regla: la cafetería puede encender
     * el control en el agua embotellada y la abarrotería apagarlo en un
     * servicio de recarga.
     */
    public function controlaExistenciaPorDefecto(): bool
    {
        return (bool) ($this->definicion['controla_existencia'] ?? false);
    }

    /**
     * El tipo de producto con que nace un producto nuevo (su slug), o null
     * para que se elija (6-dic-2026).
     */
    public function tipoPorDefecto(): ?string
    {
        $slug = $this->definicion['tipo_por_defecto'] ?? null;

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * Las formas de vender del producto que se crea desde la entrada o desde
     * el Excel (11-dic-2026): «Unidad» → el slug del tipo de producto. Vacío
     * si el negocio no lo usa.
     *
     * @return array<string, string>
     */
    public function altaRapida(): array
    {
        $formas = $this->definicion['alta_rapida'] ?? [];

        if (! is_array($formas)) {
            return [];
        }

        $salida = [];

        foreach ($formas as $nombre => $tipo) {
            if (is_string($tipo) && $tipo !== '') {
                $salida[(string) $nombre] = $tipo;
            }
        }

        return $salida;
    }

    /**
     * Cómo se cierra un precio que calcula el sistema: a qué múltiplo
     * (`paso`) y hacia dónde (`arriba` o al más `cercano`). Sin configurar,
     * hacia arriba a L 0.50 (6-dic-2026).
     *
     * @return array{paso: string, modo: 'arriba'|'cercano'}
     */
    public function redondeoDePrecio(): array
    {
        $redondeo = $this->definicion['redondeo_precio'] ?? [];
        $paso = is_array($redondeo) && is_numeric($redondeo['paso'] ?? null) ? (string) $redondeo['paso'] : '0.50';
        $modo = is_array($redondeo) && ($redondeo['modo'] ?? null) === 'cercano' ? 'cercano' : 'arriba';

        return ['paso' => $paso, 'modo' => $modo];
    }

    /**
     * ¿El costo se escribe como viene en la factura, con el ISV adentro si es
     * gravado? (10-dic-2026). El sistema lo guarda sin ISV: el sugerido y el
     * margen trabajan sobre el costo sin impuesto. Sin configurar, no: el
     * costo se escribe ya sin ISV.
     */
    public function costoConIsv(): bool
    {
        return ($this->definicion['costo_con_isv'] ?? false) === true;
    }

    /**
     * ¿Este negocio usa el módulo? (`inventario`, `gastos`, `modificadores`)
     */
    public function usa(string $modulo): bool
    {
        $modulos = $this->definicion['modulos'] ?? [];

        if (! is_array($modulos) || ! array_key_exists($modulo, $modulos)) {
            throw NegocioException::moduloDesconocido($modulo);
        }

        return (bool) $modulos[$modulo];
    }

    /**
     * Cómo se nombran las cosas en este negocio. «menú» en la cafetería,
     * «catálogo» en la abarrotería: la misma pantalla, otra palabra.
     */
    public function texto(string $clave): string
    {
        $textos = $this->definicion['textos'] ?? [];

        if (! is_array($textos) || ! isset($textos[$clave]) || ! is_string($textos[$clave])) {
            throw NegocioException::textoDesconocido($clave);
        }

        return $textos[$clave];
    }

    /**
     * El mismo texto con la primera letra en mayúscula, respetando tildes.
     * (No se llama `Texto()`: en PHP los nombres de método no distinguen
     * mayúsculas y chocaría con `texto()`.)
     */
    public function textoTitulo(string $clave): string
    {
        return Str::ucfirst($this->texto($clave));
    }

    private function cadena(string $clave): string
    {
        $valor = $this->definicion[$clave] ?? '';

        return is_string($valor) ? $valor : '';
    }
}
