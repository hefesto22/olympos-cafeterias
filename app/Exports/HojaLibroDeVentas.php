<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/**
 * Una fila por documento, ordenadas por número.
 *
 * Las anuladas van con sus columnas de dinero en cero pero SIGUEN en el
 * libro: el número se emitió y un hueco en la numeración hay que
 * justificarlo ante el SAR.
 */
class HojaLibroDeVentas implements FromArray, ShouldAutoSize, WithHeadings, WithTitle
{
    /**
     * @param array<int, array<string, string>> $filas
     */
    public function __construct(private readonly array $filas) {}

    public function title(): string
    {
        return 'Libro de ventas';
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'Fecha',
            'Ticket',
            'Factura',
            'CAI',
            'Cliente',
            'RTN',
            'Estado',
            'Exento',
            'Gravado',
            'ISV',
            'Total',
            'Motivo de anulación',
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    public function array(): array
    {
        return $this->filas;
    }
}
