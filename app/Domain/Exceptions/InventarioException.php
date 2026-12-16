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

    public static function descuentoInvalido(string $producto, string $bruto): self
    {
        return new self("El descuento de «{$producto}» no puede ser negativo ni pasar de lo que vale la línea ({$bruto}).");
    }

    public static function montoInvalido(string $que, string $valor): self
    {
        return new self("«{$valor}» no es un {$que} válido: va en lempiras, sin signo menos.");
    }

    public static function costoInvalido(string $costo): self
    {
        return new self("«{$costo}» no es un costo válido: va en lempiras y mayor que cero.");
    }

    public static function fleteSinValor(): self
    {
        return new self('El flete se reparte según lo que vale cada línea, y todas están a L 0.00. Escribí los costos o quitá el flete.');
    }
}
