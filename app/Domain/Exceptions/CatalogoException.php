<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Errores al guardar el catálogo: códigos de barra y presentaciones.
 */
final class CatalogoException extends GrupoOlympoException
{
    /**
     * §9.F2: un código no puede apuntar a dos variantes. Se rechaza y se dice
     * CUÁL lo tiene, en vez de reasignarlo al último que llegó: ahí es donde
     * nacen los faltantes.
     */
    public static function codigoDuplicado(string $codigo, string $loTiene): self
    {
        return new self("El código {$codigo} ya lo tiene «{$loTiene}». Un código de barras no puede ser de dos productos.");
    }

    public static function codigoRepetidoEnLaMatriz(string $codigo): self
    {
        return new self("El código {$codigo} está escrito en dos presentaciones de este producto.");
    }

    /**
     * La caja surtida (6-dic-2026) solo puede traer productos que llevan su
     * propia existencia: es de ahí que descuenta al venderse.
     */
    public static function surtidaInvalida(string $razon): self
    {
        return new self("La caja surtida no se puede guardar: {$razon}");
    }

    public static function duplicadoInvalido(string $razon): self
    {
        return new self("No se pudo duplicar: {$razon}");
    }

    /**
     * El producto que se crea desde la entrada o el Excel (11-dic-2026): la
     * razón va completa, para que se corrija ahí mismo.
     */
    public static function altaInvalida(string $razon): self
    {
        return new self($razon);
    }
}
