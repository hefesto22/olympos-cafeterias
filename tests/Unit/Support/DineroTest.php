<?php

declare(strict_types=1);

use App\Support\Dinero;

/*
|--------------------------------------------------------------------------
| ARITMÉTICA DE DINERO (§8.3 #1)
|--------------------------------------------------------------------------
| Esta clase decide cada centavo del sistema. Los tests van en Unit: no tocan
| base de datos y corren en milisegundos, así que no hay excusa para no
| ejecutarlos en cada cambio.
*/

it('suma sin el error de punto flotante', function (): void {
    // El caso de manual: 0.1 + 0.2 en float da 0.30000000000000004.
    expect(Dinero::redondear(Dinero::sumar('0.1', '0.2')))->toBe('0.30');

    // Y el que de verdad muerde: 70 centavos que en float no cierran.
    expect(Dinero::redondear(Dinero::sumar('0.7', '0.1')))->toBe('0.80');
});

it('redondea HALF-UP, no truncando', function (): void {
    // bcmath trunca por defecto: bcadd('1.005','0',2) daría 1.00.
    // Sin el half-up, cada línea de cada venta pierde hasta un centavo,
    // SIEMPRE en contra de la tienda.
    expect(Dinero::redondear('1.005'))->toBe('1.01');
    expect(Dinero::redondear('2.344'))->toBe('2.34');
    expect(Dinero::redondear('2.345'))->toBe('2.35');
});

it('redondea los negativos alejándose del cero', function (): void {
    // Un vuelto o una diferencia de caja negativa tiene que redondear
    // simétrico; si no, el arqueo muestra un centavo fantasma.
    expect(Dinero::redondear('-1.005'))->toBe('-1.01');
    expect(Dinero::redondear('-2.344'))->toBe('-2.34');
});

it('trata como cero lo que no es un número', function (): void {
    // En la pantalla de venta un campo vacío vale cero, no una excepción
    // con la fila enfrente.
    expect(Dinero::redondear(Dinero::n('')))->toBe('0.00');
    expect(Dinero::redondear(Dinero::n(null)))->toBe('0.00');
    expect(Dinero::redondear(Dinero::n('abc')))->toBe('0.00');
});

it('divide con precisión interna suficiente para prorratear', function (): void {
    // 100 / 3 se usa al repartir un descuento global entre tres líneas.
    // Con escala 2 el residuo se pierde; con escala interna 12, no.
    $tercio = Dinero::dividir('100', '3');

    expect(Dinero::redondear(Dinero::multiplicar($tercio, '3')))->toBe('100.00');
});

it('devuelve cero al dividir entre cero en vez de reventar', function (): void {
    // Pasa al prorratear un descuento sobre una venta sin líneas.
    expect(Dinero::redondear(Dinero::dividir('100', '0')))->toBe('0.00');
});

it('desglosa el ISV HACIA ATRÁS desde un precio con impuesto incluido', function (): void {
    // §8.3 #2: la etiqueta dice lo que la clienta paga.
    // base = total / (1 + tasa);  isv = total − base.
    $total = '115.00';
    $base = Dinero::dividir($total, Dinero::sumar('1', '0.15'));
    $isv = Dinero::restar($total, $base);

    expect(Dinero::redondear($base))->toBe('100.00')
        ->and(Dinero::redondear($isv))->toBe('15.00')
        // Y lo que de verdad importa: base + isv cuadra EXACTO con la etiqueta.
        ->and(Dinero::redondear(Dinero::sumar($base, $isv)))->toBe('115.00');
});

it('nunca desvía el total al desglosar un precio feo', function (): void {
    // 33.33 con ISV incluido: el caso donde base × tasa sumado al total
    // se pasa un centavo y la clienta reclama contra la etiqueta.
    $total = '33.33';
    $base = Dinero::dividir($total, '1.15');
    $isv = Dinero::restar($total, $base);

    expect(Dinero::redondear(Dinero::sumar($base, $isv)))->toBe('33.33');
});

it('compara sin sorpresas de precisión', function (): void {
    expect(Dinero::comparar('10.00', '10.001'))->toBe(0)   // a 2 decimales, iguales
        ->and(Dinero::comparar('10.01', '10.00'))->toBe(1)
        ->and(Dinero::esCero('0.000'))->toBeTrue()
        ->and(Dinero::esNegativo('-0.01'))->toBeTrue();
});

it('formatea al estilo hondureño', function (): void {
    expect(Dinero::formatear('1250'))->toBe('L 1,250.00')
        ->and(Dinero::formatear('0'))->toBe('L 0.00');
});

it('formatea un costo con los decimales que dicen algo, sin float', function (): void {
    expect(Dinero::formatearCosto('12.5000'))->toBe('L 12.50')
        ->and(Dinero::formatearCosto('726.1842'))->toBe('L 726.1842')   // golden §9.C9.2
        ->and(Dinero::formatearCosto('726.18421'))->toBe('L 726.1842')
        ->and(Dinero::formatearCosto('0.33335'))->toBe('L 0.3334')       // half-up
        ->and(Dinero::formatearCosto('13797.5'))->toBe('L 13,797.50')
        ->and(Dinero::formatearCosto('1234567.1'))->toBe('L 1,234,567.10')
        ->and(Dinero::formatearCosto('0'))->toBe('L 0.00')
        ->and(Dinero::formatearCosto('-15.25'))->toBe('L -15.25')
        ->and(Dinero::formatearCosto('-0.00001'))->toBe('L 0.00');
});
