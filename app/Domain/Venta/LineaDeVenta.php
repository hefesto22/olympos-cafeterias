<?php

declare(strict_types=1);

namespace App\Domain\Venta;

/**
 * Una línea tal como la arma la pantalla de venta, ANTES de calcular.
 *
 * Es un objeto de entrada inmutable: la calculadora no toca la base de datos
 * ni Eloquent, así que se puede probar el motor de dinero sin levantar nada.
 * Los datos ya vienen resueltos desde la variante — eso es a propósito: lo que
 * se congela en la venta es lo que había AL VENDER (§8.4).
 */
final readonly class LineaDeVenta
{
    /**
     * @param array<int, array{nombre: string, precio_extra: string, modificador_id?: int|null}> $modificadores
     */
    public function __construct(
        public int $varianteId,
        public string $descripcion,
        public string $cantidad,
        public string $precioUnitario,
        public string $tasaIsv,
        public string $costoUnitario = '0',
        public array $modificadores = [],
        public string $descuento = '0',
        public ?string $codigoBarraUsado = null,
    ) {}
}
