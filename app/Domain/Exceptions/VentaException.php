<?php

declare(strict_types=1);

namespace App\Domain\Exceptions;

use App\Support\Dinero;

/**
 * Errores de negocio al cobrar (§8.4).
 *
 * Los mensajes están escritos para la cajera con la fila enfrente: dicen qué
 * pasó y qué hacer, no qué clase falló.
 */
final class VentaException extends GrupoOlympoException
{
    public static function sinLineas(): self
    {
        return new self('No se puede cobrar una venta sin productos.');
    }

    public static function pagoInsuficiente(string $total, string $pagado): self
    {
        $falta = Dinero::formatear(Dinero::restar($total, $pagado));

        return new self("El pago no alcanza: faltan {$falta}.");
    }

    /**
     * El vuelto solo sale del efectivo: no se le puede devolver cambio a
     * alguien que pagó de más con tarjeta.
     */
    public static function vueltoSinEfectivo(string $exceso): self
    {
        return new self(
            'El pago excede el total en '.Dinero::formatear($exceso).
            ', pero no hay suficiente efectivo para dar vuelto. Revisá los montos.'
        );
    }

    public static function facturaSinIdentificacion(string $desde): self
    {
        return new self(
            'Una factura de más de '.Dinero::formatear($desde).' no puede salir a consumidor final: '
            .'escribí el RTN o la identidad (DNI) y el nombre de quien compra.'
        );
    }

    public static function yaNoEsEditable(): self
    {
        return new self('Esta venta ya fue cobrada. Para corregirla hay que anularla.');
    }

    public static function anulacionSinMotivo(): self
    {
        return new self('Para anular una venta hay que escribir el motivo.');
    }

    public static function noSePuedeAnularUnBorrador(): self
    {
        return new self('Un borrador no se anula: se descarta.');
    }

    public static function tieneDevoluciones(string $numero): self
    {
        return new self("La venta {$numero} ya tiene devoluciones: lo que queda se devuelve, no se anula.");
    }

    public static function soloCobradasSeDevuelven(): self
    {
        return new self('Solo se puede devolver de una venta cobrada.');
    }

    public static function devolucionVacia(): self
    {
        return new self('Escribí cuánto se devuelve de al menos un producto.');
    }

    public static function devolucionSinMotivo(): self
    {
        return new self('Para devolver hay que escribir el motivo.');
    }

    public static function devuelveDeMas(string $producto, string $disponible): self
    {
        return new self("De «{$producto}» solo se pueden devolver {$disponible}.");
    }

    public static function correccionSinMotivo(): self
    {
        return new self('Para cambiar cómo se cobró hay que escribir el motivo.');
    }

    public static function pagoNoCorregible(string $numero, string $razon): self
    {
        return new self("No se puede cambiar cómo se cobró la venta {$numero}: {$razon}");
    }

    public static function pagoNoCuadra(string $total, string $pagado): self
    {
        return new self("Los pagos suman {$pagado} y la venta es de {$total}: tienen que dar lo mismo.");
    }

    public static function mismoPago(): self
    {
        return new self('Ya estaba cobrada así: no hay nada que cambiar.');
    }

    public static function cuentaSinNombre(): self
    {
        return new self('Escribí a nombre de quién queda la cuenta. Ejemplo: DOÑA MARÍA.');
    }

    public static function cuentaVacia(): self
    {
        return new self('No hay nada en pantalla para poner en espera.');
    }

    public static function pantallaOcupada(): self
    {
        return new self('Primero cobrá o poné en espera lo que está en pantalla.');
    }
}
