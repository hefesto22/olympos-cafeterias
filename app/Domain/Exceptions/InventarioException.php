<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

/**
 * Errores del inventario (§8.3 · §8.4). Escritos para quien está frente a la
 * pantalla: qué pasó y qué hacer.
 */
final class InventarioException extends GrupoOlympoException
{
    public static function sinExistencia(string $producto, string $disponible, string $pedido): self
    {
        return new self(
            "No hay suficiente «{$producto}»: el sistema tiene {$disponible} y se piden {$pedido}. ".
            'Registrá la entrada que falta, o pedile a la dueña que permita vender sin existencia.'
        );
    }

    public static function fueraDeTransaccion(): self
    {
        return new self('El kardex solo se escribe dentro de una transacción: sin ella, el bloqueo de la existencia no protege nada.');
    }

    public static function noLlevaInventario(string $producto): self
    {
        return new self(
            "«{$producto}» no lleva inventario. Encendé «Lleva inventario» en el producto antes de registrarle entradas."
        );
    }

    public static function entradaSinLineas(): self
    {
        return new self('La entrada no tiene productos. Agregá al menos una línea.');
    }

    public static function entradaYaAnulada(string $numero): self
    {
        return new self("La entrada {$numero} ya estaba anulada.");
    }

    public static function sinVencimiento(string $producto): self
    {
        return new self("«{$producto}» controla vencimiento: escribí la fecha de vencimiento del lote.");
    }

    public static function yaVencido(string $producto, string $fecha): self
    {
        return new self("«{$producto}» vence el {$fecha}: ya está vencido y no puede entrar al inventario.");
    }

    public static function sinMotivo(): self
    {
        return new self('Hace falta el motivo: es lo que la dueña va a leer el día que algo no cuadre.');
    }

    public static function cantidadInvalida(string $cantidad): self
    {
        return new self("«{$cantidad}» no es una cantidad válida.");
    }

    public static function baseInvalida(string $presentacion, string $razon): self
    {
        return new self("«{$presentacion}» no puede descontar de esa presentación: {$razon}");
    }
}
