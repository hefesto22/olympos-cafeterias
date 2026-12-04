<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones\RelationManagers;

use App\Enums\EstadoVenta;
use App\Filament\Resources\Ventas\Tables\VentasTable;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Las ventas de un turno, debajo de su corte (14-oct-2026).
 *
 * Cuando el arqueo no cuadra, la dueña abre el corte y lo primero que quiere
 * es la lista de lo que se cobró en ESE turno: el ticket que se cobró dos
 * veces, el que hubo que anular. Antes había que irse a «Ventas del día» y
 * adivinar el filtro de fecha.
 *
 * Mismas columnas y mismas acciones que el historial (VentasTable): ver,
 * reimprimir y anular, con el mismo permiso y el mismo motivo obligatorio.
 * Los borradores no se listan: no se cobraron, no son del arqueo.
 */
class VentasRelationManager extends RelationManager
{
    protected static string $relationship = 'ventas';

    protected static ?string $title = 'Ventas del turno';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedReceiptPercent;

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('numero')
            // $query sin tipo, como en VentasTable: tiparlo Builder pide sus
            // genéricos y en un cierre no hay dónde colgarlos (§9.H #13).
            ->modifyQueryUsing(fn (mixed $query): mixed => $query
                ->where('estado', '!=', EstadoVenta::Borrador->value)
                ->with(['cajero:id,name', 'pagos:id,venta_id,forma_pago,monto']))
            ->columns(VentasTable::columnas())
            ->recordActions(VentasTable::acciones())
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Este turno no tiene ventas cobradas')
            ->paginationPageOptions([25, 50, 100]);
    }
}
