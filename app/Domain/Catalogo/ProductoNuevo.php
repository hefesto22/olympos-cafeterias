<?php

declare(strict_types=1);

namespace App\Domain\Catalogo;

/**
 * Un producto con lo básico para empezar a venderlo (11-dic-2026): el que se
 * crea al escanear un código desconocido en la entrada y cada fila del Excel
 * de la primera carga. Lo demás —foto, sabores, otros códigos— se completa
 * después en el producto.
 *
 * Montos como texto (§8.3 #1). El costo va SIN ISV y por unidad de la base
 * (la unidad o la libra): quien lo arma ya lo convirtió de como venía en la
 * factura.
 *
 * Con `sabores` (la malteada de vainilla, fresa y chocolate) el código, el
 * costo y los precios van en cada sabor, y los de arriba no se usan. Con
 * `combo` es un combo de productos distintos: no lleva existencia propia ni
 * presentaciones, descuenta de lo que trae.
 */
final readonly class ProductoNuevo
{
    /**
     * @param string $seVendePor la forma de vender: «Unidad», «Libra» (config `alta_rapida`)
     * @param string $tasaIsv '0.1500', '0.1800' o '0.0000'
     * @param ?string $ganancia en porcentaje: '20'; null = sin ganancia (el precio queda como se escribió)
     * @param string $precio el de la base, con ISV
     * @param ?string $costo el de la base, sin ISV
     * @param ?string $empaque el nombre de la presentación grande: «Caja», «Fardo», «Quintal»
     * @param ?string $trae cuántas unidades (o libras) trae el empaque
     * @param list<SaborNuevo> $sabores
     * @param list<array{variante_id: int, cantidad: string}> $combo lo que trae el combo
     * @param ?string $gananciaEmpaque la del empaque, si es otra (14-dic-2026: "la unidad al 15, el paquete de 3 al 12"); null = la del producto
     */
    public function __construct(
        public string $nombre,
        public int $categoriaId,
        public string $seVendePor,
        public string $tasaIsv,
        public ?string $ganancia,
        public string $precio,
        public ?string $costo = null,
        public ?string $codigo = null,
        public ?string $empaque = null,
        public ?string $trae = null,
        public ?string $codigoEmpaque = null,
        public ?string $precioEmpaque = null,
        public array $sabores = [],
        public array $combo = [],
        public ?string $gananciaEmpaque = null,
    ) {}
}
