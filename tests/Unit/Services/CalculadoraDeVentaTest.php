<?php

declare(strict_types=1);

use App\Domain\Venta\LineaDeVenta;
use App\Services\Venta\CalculadoraDeVenta;
use App\Support\Dinero;

/*
|--------------------------------------------------------------------------
| CALCULADORA DE VENTA (§8.3)
|--------------------------------------------------------------------------
| El motor de dinero. Función pura: sin base de datos, sin Eloquent, sin
| reloj. Cada test de acá describe un centavo que se pierde si la regla no
| está — y en un POS, un centavo por línea son cientos de lempiras al mes.
*/

function calc(): CalculadoraDeVenta
{
    return new CalculadoraDeVenta;
}

/**
 * @param array<int, array{nombre: string, precio_extra: string}> $modificadores
 */
function linea(
    string $precio,
    string $cantidad = '1',
    string $tasa = '0.15',
    array $modificadores = [],
    string $descuento = '0',
): LineaDeVenta {
    return new LineaDeVenta(
        varianteId: 1,
        descripcion: 'Producto',
        cantidad: $cantidad,
        precioUnitario: $precio,
        tasaIsv: $tasa,
        modificadores: $modificadores,
        descuento: $descuento,
    );
}

it('desglosa el ISV hacia atrás desde el precio de la etiqueta', function (): void {
    $venta = calc()->calcular([linea('115.00')]);

    expect($venta->total)->toBe('115.00')
        ->and($venta->baseImponible)->toBe('100.00')
        ->and($venta->isv)->toBe('15.00');
});

it('garantiza que base + isv es EXACTAMENTE el total, con precios feos', function (): void {
    // 33.33 es el caso donde `isv = base × tasa` sumado al total se pasa un
    // centavo y el ticket no cuadra con la etiqueta.
    foreach (['33.33', '0.01', '999.99', '7.77', '1.01'] as $precio) {
        $venta = calc()->calcular([linea($precio)]);

        expect(Dinero::redondear(Dinero::sumar($venta->baseImponible, $venta->isv)))
            ->toBe($venta->total)
            ->and($venta->total)->toBe(Dinero::redondear($precio));
    }
});

it('multiplica por la cantidad antes de desglosar', function (): void {
    $venta = calc()->calcular([linea('55.00', cantidad: '3')]);

    expect($venta->total)->toBe('165.00')
        ->and(Dinero::redondear(Dinero::sumar($venta->baseImponible, $venta->isv)))->toBe('165.00');
});

it('suma los modificadores al precio ANTES de multiplicar por la cantidad', function (): void {
    // Dos lattes con leche de almendra pagan el recargo dos veces.
    $venta = calc()->calcular([
        linea('55.00', cantidad: '2', modificadores: [
            ['nombre' => 'Leche de almendra', 'precio_extra' => '20.00'],
        ]),
    ]);

    expect($venta->total)->toBe('150.00'); // (55 + 20) × 2
});

it('trata los modificadores sin cargo como lo que son: cero', function (): void {
    $venta = calc()->calcular([
        linea('45.00', modificadores: [['nombre' => 'Sin azúcar', 'precio_extra' => '0.00']]),
    ]);

    expect($venta->total)->toBe('45.00');
});

it('maneja DOS TASAS de ISV en la misma factura (C5)', function (): void {
    // El caso que se rompe en silencio: café al 15% y cerveza al 18%.
    $venta = calc()->calcular([
        linea('115.00', tasa: '0.15'),
        linea('118.00', tasa: '0.18'),
    ]);

    expect($venta->total)->toBe('233.00')
        ->and($venta->baseImponible)->toBe('200.00')
        ->and($venta->isv)->toBe('33.00')
        // Y la invariante de siempre, ahora con tasas mezcladas.
        ->and(Dinero::redondear(Dinero::sumar($venta->baseImponible, $venta->isv)))->toBe('233.00');
});

it('prorratea el descuento global proporcional a cada línea', function (): void {
    $venta = calc()->calcular([linea('100.00'), linea('300.00')], descuentoGlobal: '40.00');

    // 40 repartido 1:3 → 10 y 30.
    expect($venta->lineas[0]->total)->toBe('90.00')
        ->and($venta->lineas[1]->total)->toBe('270.00')
        ->and($venta->total)->toBe('360.00');
});

it('carga el residuo del prorrateo a la línea de mayor subtotal', function (): void {
    // 10.00 entre tres líneas iguales da 3.33 × 3 = 9.99: falta un centavo.
    $venta = calc()->calcular(
        [linea('100.00'), linea('100.00'), linea('200.00')],
        descuentoGlobal: '10.00',
    );

    $sumaLineas = Dinero::redondear(Dinero::sumar(
        ...array_map(fn ($l): string => $l->total, $venta->lineas)
    ));

    // Lo que importa no es en qué línea cayó el centavo, sino que el total
    // descontado sea EXACTAMENTE 10.00 menos que el subtotal.
    expect($sumaLineas)->toBe($venta->total)
        ->and($venta->total)->toBe('390.00')
        ->and($venta->descuento)->toBe('10.00');
});

it('el total de la venta es la suma de las líneas ya redondeadas', function (): void {
    // Si los totales se calcularan aparte, el ticket podría mostrar líneas
    // que suman 99.99 y un total de 100.00.
    $venta = calc()->calcular([linea('33.33'), linea('33.33'), linea('33.34')]);

    $sumaLineas = Dinero::redondear(Dinero::sumar(
        ...array_map(fn ($l): string => $l->total, $venta->lineas)
    ));

    expect($sumaLineas)->toBe($venta->total)->toBe('100.00');
});

it('nunca deja una línea en negativo por un descuento excesivo', function (): void {
    // El CHECK de la base rechazaría un total negativo; acá se corta antes.
    $venta = calc()->calcular([linea('50.00', descuento: '80.00')]);

    expect($venta->total)->toBe('0.00')
        ->and($venta->baseImponible)->toBe('0.00');
});

it('no permite descontar más que el valor de la venta', function (): void {
    $venta = calc()->calcular([linea('100.00')], descuentoGlobal: '500.00');

    expect($venta->descuento)->toBe('100.00')
        ->and($venta->total)->toBe('0.00');
});

it('devuelve todo en cero cuando no hay líneas', function (): void {
    $venta = calc()->calcular([]);

    expect($venta->lineas)->toBe([])
        ->and($venta->total)->toBe('0.00')
        ->and($venta->isv)->toBe('0.00');
});

it('respeta los productos exentos de ISV', function (): void {
    $venta = calc()->calcular([linea('50.00', tasa: '0')]);

    expect($venta->baseImponible)->toBe('50.00')
        ->and($venta->isv)->toBe('0.00');
});
