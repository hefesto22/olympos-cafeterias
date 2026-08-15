<?php

declare(strict_types=1);

namespace App\Exports;

use App\Services\Fiscal\DeclaracionIsvService;
use Maatwebsite\Excel\Concerns\Export;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * El archivo que se le pasa al contador.
 *
 * Dos hojas y en este orden a propósito:
 *
 *  1. RESUMEN — cuánto se vendió, cuánto es exento, cuánto gravado por tasa y
 *     cuánto ISV hay que pagar. Es la hoja que la dueña mira.
 *  2. LIBRO DE VENTAS — una fila por documento, anuladas incluidas. Es la que
 *     el contador carga en su sistema.
 *
 * Las dos salen de los mismos snapshots congelados al cobrar (§8.4): el
 * archivo de marzo sigue diciendo lo mismo si se exporta en diciembre.
 */
/*
 * `Export` va explícito además de `WithMultipleSheets`.
 *
 * En Maatwebsite 4, `Export` es la interfaz marcadora que exige
 * `Excel::download()`, y `WithMultipleSheets` NO la extiende —las de una sola
 * hoja, como FromArray, sí—. Sin ella el archivo se arma bien y revienta
 * recién al descargarlo, con un TypeError que no menciona la causa.
 */
class DeclaracionIsvExport implements Export, WithMultipleSheets
{
    use Exportable;

    public function __construct(
        private readonly int $anio,
        private readonly int $mes,
        private readonly DeclaracionIsvService $declaracion,
    ) {}

    /**
     * @return array<int, object>
     */
    public function sheets(): array
    {
        return [
            new HojaResumenIsv($this->declaracion->paraMes($this->anio, $this->mes)),
            new HojaLibroDeVentas($this->declaracion->libroDeVentas($this->anio, $this->mes)),
        ];
    }

    public function nombreDeArchivo(): string
    {
        return sprintf('isv-%d-%02d.xlsx', $this->anio, $this->mes);
    }
}
