<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Widgets\AvisosWidget;
use App\Filament\Widgets\MasVendidosDeLaSemanaWidget;
use App\Filament\Widgets\VentasDelDiaWidget;
use App\Models\CajaSesion;
use BackedEnum;
use Filament\Pages\Dashboard;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;

/**
 * La portada del panel.
 *
 * ── El orden es el mensaje ───────────────────────────────────────────────
 *  1. AVISOS — lo que hay que atender: turno sin abrir, CAI por acabarse,
 *     fotos que faltan. Arriba porque piden una acción.
 *  2. EL DÍA — cuánto se vendió, contra ayer, y cómo se pagó.
 *  3. LA SEMANA — qué se mueve.
 *
 * Al revés, la dueña entra, ve un número lindo y no se entera de que la caja
 * lleva media hora sin abrir.
 *
 * ── Reemplaza al Dashboard de Filament ───────────────────────────────────
 * En vez de dejar el genérico y colgarle widgets sueltos, esta página FIJA
 * cuáles van y en qué orden. Con el descubrimiento automático, un widget
 * nuevo aparece donde caiga y el orden deja de significar algo.
 */
class Escritorio extends Dashboard
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHome;

    public function getTitle(): string
    {
        return 'Escritorio';
    }

    public static function getNavigationLabel(): string
    {
        return 'Escritorio';
    }

    public function getSubheading(): ?string
    {
        $abierta = CajaSesion::query()->abiertas()->first();

        $dia = $abierta instanceof CajaSesion
            ? $abierta->fecha_operacion
            : Carbon::today();

        // El DÍA DE CAJA, no la fecha del sistema (§7.5): si la cafetería
        // cierra a la 1 am, lo de madrugada todavía es del día anterior.
        return 'Día de caja '.$dia->format('d/m/Y');
    }

    /**
     * @return int|array<string, ?int>
     */
    public function getColumns(): int|array
    {
        // La firma la manda el padre (Dashboard): int|array, nada mas.
        // Poner string aqui es ampliarla y PHP lo rechaza en carga de clase,
        // asi que revienta con FatalError antes de que corra una sola linea.
        return 4;
    }

    /**
     * @return array<int, class-string>
     */
    public function getWidgets(): array
    {
        return [
            AvisosWidget::class,
            VentasDelDiaWidget::class,
            MasVendidosDeLaSemanaWidget::class,
        ];
    }
}
