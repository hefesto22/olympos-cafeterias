<?php

declare(strict_types=1);

use App\Models\Unidad;

/*
|--------------------------------------------------------------------------
| CUÁNTO TRAE UNA PRESENTACIÓN, CON PALABRAS (14-oct-2026)
|--------------------------------------------------------------------------
| "Quintal de 100 libras" en vez de "Quintal ×100": la cantidad en el plural
| correcto de la unidad del producto. Sin base de datos: es solo texto.
*/

function unidadLlamada(string $nombre): Unidad
{
    return new Unidad(['nombre' => $nombre, 'abreviatura' => 'x']);
}

it('pone el plural de las unidades que se siembran', function (string $nombre, string $cantidad, string $esperado): void {
    expect(unidadLlamada($nombre)->enTexto($cantidad))->toBe($esperado);
})->with([
    'unidades'   => ['Unidad', '12', '12 unidades'],
    'libras'     => ['Libra', '100', '100 libras'],
    'kilogramos' => ['Kilogramo', '2.500', '2.5 kilogramos'],
    'litros'     => ['Litro', '3', '3 litros'],
    'paquetes'   => ['Paquete', '6', '6 paquetes'],
    'docenas'    => ['Docena', '2', '2 docenas'],
    'pares'      => ['Par', '4', '4 pares'],
    'galones'    => ['Galón', '5', '5 galones'],
]);

it('en singular cuando es uno', function (): void {
    expect(unidadLlamada('Libra')->enTexto('1.000'))->toBe('1 libra')
        ->and(unidadLlamada('Unidad')->enTexto('1'))->toBe('1 unidad');
});

it('media libra va en plural, como se dice', function (): void {
    expect(unidadLlamada('Libra')->enTexto('0.5'))->toBe('0.5 libras');
});
