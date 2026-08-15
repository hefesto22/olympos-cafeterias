<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * La hoja que mira la dueña: cuánto entró y cuánto hay que pagar.
 *
 * Sin encabezados de tabla a propósito — no son datos tabulares, es un
 * resumen con etiquetas a la izquierda y montos a la derecha, que es como se
 * lee una declaración.
 */
class HojaResumenIsv implements FromArray, ShouldAutoSize, WithTitle
{
    /**
     * @param array<string, mixed> $datos
     */
    public function __construct(private readonly array $datos) {}

    public function title(): string
    {
        return 'Resumen';
    }

    /**
     * @return array<int, array<int, string>>
     */
    public function array(): array
    {
        $d = $this->datos;

        $filas = [
            ['DECLARACIÓN DE ISV — '.$d['etiqueta']],
            ['Período', $d['desde'].' al '.$d['hasta']],
            [],
            ['VENTAS DEL PERÍODO'],
            ['Documentos cobrados', (string) $d['ventas']],
            ['Total vendido', $d['total']],
            ['  De los cuales, con factura (CAI)', $d['facturado']],
            ['  De los cuales, ticket interno', $d['ticketInterno']],
            [],
            ['DESGLOSE'],
            ['Exento', $d['exento']],
        ];

        /** @var array<int, array{tasa: string, porcentaje: string, base: string, isv: string}> $porTasa */
        $porTasa = $d['porTasa'];

        foreach ($porTasa as $tramo) {
            $filas[] = ['Gravado '.$tramo['porcentaje'], $tramo['base']];
            $filas[] = ['ISV '.$tramo['porcentaje'], $tramo['isv']];
        }

        $filas[] = ['Gravado total', $d['gravado']];
        $filas[] = [];
        $filas[] = ['LIQUIDACIÓN'];
        $filas[] = ['ISV débito (ventas)', $d['isvDebito']];
        /*
         * El crédito va explícito en cero y con su nota: todavía no hay módulo
         * de compras. Omitir la línea le haría creer al contador que el dato
         * está considerado.
         */
        $filas[] = ['ISV crédito (compras)', $d['isvCredito'], 'Sin módulo de compras: cargar aparte'];
        $filas[] = ['ISV A PAGAR', $d['aPagar']];

        if ((int) $d['anuladas'] > 0) {
            $filas[] = [];
            $filas[] = ['ANULADAS'];
            $filas[] = ['Documentos anulados', (string) $d['anuladas'], 'Ver detalle en la hoja Libro de ventas'];
            $filas[] = ['Monto anulado (no suma al ISV)', $d['totalAnulado']];
        }

        $filas[] = [];
        $filas[] = ['Montos en lempiras. Generado desde el punto de venta a partir de los documentos emitidos.'];
        $filas[] = ['Este archivo NO es una declaración presentada ante el SAR: es el insumo para prepararla.'];

        return $filas;
    }
}
