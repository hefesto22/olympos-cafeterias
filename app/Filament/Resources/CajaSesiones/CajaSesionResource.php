<?php

declare(strict_types=1);

namespace App\Filament\Resources\CajaSesiones;

use App\Filament\Resources\CajaSesiones\Pages\ListCajaSesiones;
use App\Filament\Resources\CajaSesiones\Pages\ViewCajaSesion;
use App\Filament\Resources\CajaSesiones\RelationManagers\VentasRelationManager;
use App\Filament\Resources\CajaSesiones\Schemas\CajaSesionInfolist;
use App\Filament\Resources\CajaSesiones\Tables\CajaSesionesTable;
use App\Models\CajaSesion;
use App\Support\Permisos;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Historial de cortes de caja (§8.4).
 *
 * ── Para qué existe ──────────────────────────────────────────────────────
 * El arqueo se hacía a ciegas, se veía una vez y se perdía. Un faltante solo
 * significa algo comparado contra los turnos anteriores: uno de L 20 un
 * martes es un vuelto mal dado; L 20 todos los días de la semana es otra
 * cosa. Sin este listado, esa diferencia no se puede ver.
 *
 * ── Solo lectura ─────────────────────────────────────────────────────────
 * Un arqueo cerrado no se edita ni se borra: es el respaldo de lo que se
 * contó esa noche. Se abre, se lee y se imprime.
 */
class CajaSesionResource extends Resource
{
    protected static ?string $model = CajaSesion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLockClosed;

    protected static ?string $modelLabel = 'Corte de caja';

    protected static ?string $pluralModelLabel = 'Cortes de caja';

    // Sin esto Filament titula «Cortes De Caja» (14-oct-2026).
    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Operación';
    }

    public static function getNavigationLabel(): string
    {
        return 'Cortes de caja';
    }

    public static function getBreadcrumb(): string
    {
        return 'Cortes';
    }

    public static function table(Table $table): Table
    {
        return CajaSesionesTable::configure($table);
    }

    public static function infolist(Schema $schema): Schema
    {
        return CajaSesionInfolist::configure($schema);
    }

    public static function getEloquentQuery(): Builder
    {
        /*
         * 5-dic-2026: la cajera ve SUS turnos; quien revisa cierres (la dueña)
         * ve los de todas las cajas. Misma regla en el aviso del escritorio
         * (§9.E6).
         */
        $usuario = auth()->user();

        return parent::getEloquentQuery()
            ->with([
                'caja:id,nombre',
                'usuario:id,name',
                'cerradaPor:id,name',
            ])
            ->when(
                $usuario !== null && ! $usuario->can(Permisos::revisarCaja()),
                fn (Builder $q) => $q->where('usuario_id', $usuario?->id),
            );
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCajaSesiones::route('/'),
            'view'  => ViewCajaSesion::route('/{record}'),
        ];
    }

    /**
     * Las ventas del turno, debajo del corte (14-oct-2026): es donde se busca
     * el ticket cuando el arqueo no cuadra.
     */
    public static function getRelations(): array
    {
        return [
            VentasRelationManager::class,
        ];
    }

    /**
     * El turno se abre y se cierra desde la pantalla de venta, que es donde
     * está la cajera con la plata en la mano (§11).
     */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(mixed $record): bool
    {
        return false;
    }

    public static function canDelete(mixed $record): bool
    {
        return false;
    }
}
