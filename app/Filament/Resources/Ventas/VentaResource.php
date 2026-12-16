<?php

declare(strict_types=1);

namespace App\Filament\Resources\Ventas;

use App\Filament\Resources\Ventas\Pages\ListVentas;
use App\Filament\Resources\Ventas\Pages\ViewVenta;
use App\Filament\Resources\Ventas\Schemas\VentaInfolist;
use App\Filament\Resources\Ventas\Tables\VentasTable;
use App\Models\Venta;
use App\Support\Permisos;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Historial de ventas (§8.4).
 *
 * ── SIN formulario, a propósito ──────────────────────────────────────────
 * Una venta cobrada es APPEND-ONLY: no se edita ni se borra. Este Resource
 * tiene listado y detalle, y nada más. Si mañana alguien necesita "corregir"
 * una venta, la respuesta es anularla con motivo y volver a cobrarla — que es
 * justamente lo que deja rastro.
 *
 * ── Lo que la dueña viene a buscar ───────────────────────────────────────
 * Dos preguntas, y el listado tiene que contestarlas sin que nadie explique
 * cómo se usa: "¿cuánto vendí hoy?" y "¿qué pasó con el ticket 47?". Por eso
 * el filtro arranca en el día de caja de hoy y las tarjetas de arriba suman
 * solo lo cobrado.
 */
class VentaResource extends Resource
{
    protected static ?string $model = Venta::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $recordTitleAttribute = 'numero';

    protected static ?string $modelLabel = 'Venta';

    protected static ?string $pluralModelLabel = 'Ventas';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationLabel(): string
    {
        return 'Ventas del día';
    }

    public static function getBreadcrumb(): string
    {
        return 'Ventas';
    }

    public static function table(Table $table): Table
    {
        return VentasTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return VentaInfolist::configure($schema);
    }

    /**
     * Eager loading con columnas nombradas (§10.6). Sin esto, un día de 200
     * ventas hace 200 queries solo para escribir el nombre de la cajera, y
     * otras 200 para pintar las formas de pago.
     */
    public static function getEloquentQuery(): Builder
    {
        // 5-dic-2026: cada cajera ve lo que ELLA vendió; el administrador, todo.
        $usuario = auth()->user();

        return parent::getEloquentQuery()
            ->with([
                'cajero:id,name',
                'pagos:id,venta_id,forma_pago,monto',
                // «Cambiar pago» mira el turno de cada fila (15-dic-2026).
                'cajaSesion:id,estado,usuario_id',
            ])
            ->when(
                $usuario !== null && ! $usuario->can(Permisos::revisarCaja()),
                fn (Builder $q) => $q->where('cajero_id', $usuario?->id),
            );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVentas::route('/'),
            'view'  => ViewVenta::route('/{record}'),
        ];
    }

    public static function getGloballySearchableAttributes(): array
    {
        return ['numero', 'numero_fiscal'];
    }

    /**
     * Una venta cobrada no se edita ni se borra: se anula con motivo (§8.4).
     * Estos dos guardan la puerta aunque alguien registre las acciones por
     * error más adelante.
     */
    public static function canEdit(mixed $record): bool
    {
        return false;
    }

    public static function canDelete(mixed $record): bool
    {
        return false;
    }

    public static function canCreate(): bool
    {
        // Las ventas nacen en la pantalla de venta, que es la única puerta que
        // las escribe (§11). Crear una a mano acá saltearía el correlativo,
        // los snapshots y el CAI.
        return false;
    }
}
