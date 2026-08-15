<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cais;

use App\Filament\Resources\Cais\Pages\ManageCais;
use App\Filament\Resources\Cais\Schemas\CaiForm;
use App\Filament\Resources\Cais\Tables\CaisTable;
use App\Models\Cai;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * CAI del SAR (§8.5).
 *
 * Lo que se carga acá viene TAL CUAL de la resolución del SAR: el código, el
 * rango autorizado y la fecha límite. No hay nada que inventar ni calcular —
 * y por eso el formulario no adivina nada.
 *
 * ── Se carga poco y se vence sin avisar ──────────────────────────────────
 * Un CAI dura meses y se acaba de golpe: se agota el rango o llega la fecha.
 * Por eso el listado pone al frente cuántos números quedan y cuántos días
 * faltan, en vez de esconderlos en el detalle.
 */
class CaiResource extends Resource
{
    protected static ?string $model = Cai::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static ?string $recordTitleAttribute = 'codigo';

    protected static ?string $modelLabel = 'CAI';

    protected static ?string $pluralModelLabel = 'CAI';

    protected static ?int $navigationSort = 6;

    public static function getNavigationGroup(): ?string
    {
        return 'Configuración';
    }

    public static function getNavigationLabel(): string
    {
        return 'CAI y facturación';
    }

    public static function getBreadcrumb(): string
    {
        return 'CAI';
    }

    /**
     * Avisa en la barra lateral cuando un CAI se está por acabar. Tramitar uno
     * nuevo en el SAR no es instantáneo, así que enterarse cuando ya no quedan
     * números es enterarse tarde.
     */
    public static function getNavigationBadge(): ?string
    {
        $enRiesgo = Cai::query()->activos()->get()
            ->filter(fn (Cai $cai): bool => $cai->porAgotarse() || $cai->estaVencido())
            ->count();

        return $enRiesgo > 0 ? (string) $enRiesgo : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function form(Schema $schema): Schema
    {
        return CaiForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CaisTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('tienda:id,nombre,codigo');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCais::route('/'),
        ];
    }
}
