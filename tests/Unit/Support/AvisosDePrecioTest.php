<?php

declare(strict_types=1);

use App\Domain\ValueObjects\CodigoBarras;
use App\Support\AvisosDePrecio;
use App\Support\NombreDeProducto;

/*
|--------------------------------------------------------------------------
| PRESENTACIONES, PRECIOS Y CÓDIGOS (14-dic-2026)
|--------------------------------------------------------------------------
| "No hagas solo lo que yo te diga, pensá más allá". Lógica pura: el aviso de
| pérdida, el empaque más caro que sueltas, el código del fardo que lleva el
| de la unidad y los nombres que son el mismo aunque cambie la tilde.
*/

// ── Con pérdida ──────────────────────────────────────────────────────────

it('GOLDEN · avisa cuando el precio no cubre el costo con ISV, y calla cuando sí', function (): void {
    // Costo L 40.00 sin ISV al 15 % = L 46.00 con ISV.
    expect(AvisosDePrecio::costoConIsv('40.0000', '0.1500'))->toBe('46.00')
        ->and(AvisosDePrecio::conPerdida('45.00', '40.0000', '0.1500'))->toBe('Se vende con pérdida: a L 45.00 y cuesta L 46.00 con ISV.')
        // Justo el costo no es pérdida: no gana, pero no pierde.
        ->and(AvisosDePrecio::conPerdida('46.00', '40.0000', '0.1500'))->toBeNull()
        ->and(AvisosDePrecio::conPerdida('52.00', '40.0000', '0.1500'))->toBeNull();
});

it('el exento compara contra el costo solo, y sin costo todavía no avisa', function (): void {
    expect(AvisosDePrecio::conPerdida('9.00', '10.0000', '0.0000'))->toBe('Se vende con pérdida: a L 9.00 y cuesta L 10.00.')
        ->and(AvisosDePrecio::conPerdida('9.00', '0', '0.1500'))->toBeNull()
        ->and(AvisosDePrecio::conPerdida(null, '10', '0.1500'))->toBeNull()
        ->and(AvisosDePrecio::conPerdida('', '10', '0.1500'))->toBeNull();
});

it('el fardo de 24 compara contra 24 veces el costo de la unidad', function (): void {
    // La unidad a L 10.75 exenta: el fardo cuesta L 258.00.
    expect(AvisosDePrecio::conPerdida('250.00', bcmul('10.7500', '24', 4), '0.0000'))->toBe('Se vende con pérdida: a L 250.00 y cuesta L 258.00.')
        ->and(AvisosDePrecio::conPerdida('276.00', bcmul('10.7500', '24', 4), '0.0000'))->toBeNull();
});

// ── Más caro que sueltas ─────────────────────────────────────────────────

it('el fardo más caro que las sueltas avisa; el de promoción, más barato, no', function (): void {
    // Unidad L 15.00 × 24 = L 360.00. Escribieron 3,250 en vez de 325.
    expect(AvisosDePrecio::masCaraQueSueltas('3250.00', '24', '15.00', 'FARDO'))
        ->toBe('FARDO de 24 a L 3,250.00 sale más caro que 24 sueltas (L 360.00).')
        ->and(AvisosDePrecio::masCaraQueSueltas('360.00', '24', '15.00', 'FARDO'))->toBeNull()
        // "La unidad al 15, el paquete de 3 al 12": el paquete es más barato.
        ->and(AvisosDePrecio::masCaraQueSueltas('33.00', '3', '12.00', 'PAQUETE'))->toBeNull()
        ->and(AvisosDePrecio::masCaraQueSueltas('400.00', '24', null, 'FARDO'))->toBeNull();
});

// ── El código del fardo ──────────────────────────────────────────────────

it('del código de 14 dígitos del fardo sale el de la unidad', function (): void {
    // 1 + 742100019876 + 2  →  742100019876 + 5.
    expect(CodigoBarras::unidadDelEmpaque('17421000198762'))->toBe('7421000198765')
        // El fósforo de La Hondureña: el código del fardo de la factura.
        ->and(CodigoBarras::unidadDelEmpaque('17401145500408'))->toBe('7401145500401')
        // Un UPC adentro sale con su 0, como lo guarda `normalizar`.
        ->and(CodigoBarras::unidadDelEmpaque('10012000001298'))->toBe(CodigoBarras::normalizar('012000001291'))
        ->and(CodigoBarras::esEan13Valido((string) CodigoBarras::unidadDelEmpaque('17421000198762')))->toBeTrue();
});

it('no adivina: verificador malo, indicador 0 o 9, o largo distinto, es null', function (string $codigo): void {
    expect(CodigoBarras::unidadDelEmpaque($codigo))->toBeNull();
})->with([
    'verificador malo'    => ['17421000198763'],
    'indicador 0'         => ['07421000198765'],
    'indicador 9'         => ['97421000198768'],
    'EAN-13 de la unidad' => ['7421000198765'],
    'con letras'          => ['1742100019876A'],
]);

// ── Los nombres ──────────────────────────────────────────────────────────

it('dos nombres son el mismo si solo cambian mayúsculas, tildes o espacios; la Ñ cuenta', function (): void {
    expect(NombreDeProducto::clave('CHÍCHARO'))->toBe(NombreDeProducto::clave('chicharo'))
        ->and(NombreDeProducto::clave('  Azúcar   Cañal 1 LB '))->toBe('azucar cañal 1 lb')
        ->and(NombreDeProducto::clave('PAPEL HIGIÉNICO'))->toBe(NombreDeProducto::clave('Papel Higienico'))
        ->and(NombreDeProducto::clave('AÑO'))->not->toBe(NombreDeProducto::clave('ANO'))
        ->and(NombreDeProducto::limpio('  COCA   COLA  '))->toBe('COCA COLA');
});

it('la expresión de SQL quita lo mismo que la clave de PHP', function (): void {
    expect(NombreDeProducto::EXPRESION)->toBe("translate(lower(nombre), 'ÁÉÍÓÚÜÑáéíóúü', 'aeiouuñaeiouu')");
});
