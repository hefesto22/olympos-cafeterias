<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\ActualizacionException;
use App\Enums\Rol;
use App\Services\Instalacion\ActualizadorDeLaTienda;
use BackedEnum;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Sistema → Actualización (5-dic-2026).
 *
 * Mauricio: "agregale un botón que diga Actualización y le dé Instalar
 * ahora". Las versiones nuevas igual se instalan solas de noche o al prender
 * la PC; esto es para no esperar.
 *
 * Solo en la PC de la tienda (POS_SERVIDOR_LOCAL): en la copia en la nube no
 * hay nada que actualizar desde aquí. La dueña, soporte y la CAJERA
 * (11-dic-2026, Mauricio: "que la cajera también pueda descargar las
 * actualizaciones": es la que está en la PC; la dueña no siempre). El
 * cinturón sigue siendo el turno: no se instala con una caja abierta
 * (`ActualizadorDeLaTienda::instalarAhora`). El administrador no, hasta que
 * se pida. No lleva permiso de Shield (excluida en
 * config/filament-shield.php), igual que Tipo de negocio.
 */
class ActualizacionPage extends Page
{
    protected string $view = 'filament.pages.actualizacion';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPathRoundedSquare;

    protected static ?string $slug = 'actualizacion';

    /** Ya se pidió instalar: la página deja de consultar y espera a que vuelva el sistema. */
    public bool $instalando = false;

    public function getTitle(): string
    {
        return 'Actualización';
    }

    public function getSubheading(): string
    {
        return 'Las versiones nuevas se instalan solas de noche o al prender la PC. Desde aquí se puede instalar ya.';
    }

    public static function getNavigationLabel(): string
    {
        return 'Actualización';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Sistema';
    }

    public static function getNavigationSort(): ?int
    {
        return 99;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return config('pos.servidor_local') === true
            && config('pos.espejo') !== true
            && $user !== null
            && method_exists($user, 'hasAnyRole')
            && $user->hasAnyRole([Utils::getSuperAdminName(), Rol::Duena->value, Rol::Cajera->value]);
    }

    /**
     * @return array{instalada: string, nueva: ?string, revisado: string, mensaje: string, configurado: bool, turno_abierto: bool}
     */
    public function datos(): array
    {
        $actualizador = app(ActualizadorDeLaTienda::class);
        $estado = $actualizador->estado();
        $instalada = $actualizador->versionInstalada();

        return [
            'instalada'     => $instalada === ActualizadorDeLaTienda::SIN_VERSION ? 'Sin número de versión' : self::legible($instalada),
            'nueva'         => ($nueva = $actualizador->versionNueva()) === null ? null : self::legible($nueva),
            'revisado'      => $estado['revisado'] ?? '',
            'mensaje'       => $estado['mensaje'] ?? '',
            'configurado'   => $estado !== null,
            'turno_abierto' => $actualizador->hayTurnoAbierto(),
        ];
    }

    /**
     * 2026-12-05_1123 → 05/12/2026 11:23
     */
    public static function legible(string $version): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})_(\d{2})(\d{2})$/', $version, $p) !== 1) {
            return $version;
        }

        return "{$p[3]}/{$p[2]}/{$p[1]} {$p[4]}:{$p[5]}";
    }

    public function buscarAction(): Action
    {
        return Action::make('buscar')
            ->label('Buscar actualización')
            ->icon('heroicon-m-magnifying-glass')
            ->color('gray')
            ->hidden(fn (): bool => $this->instalando)
            ->action(function (): void {
                try {
                    app(ActualizadorDeLaTienda::class)->buscar();
                    Notification::make()->success()
                        ->title('Buscando…')
                        ->body('En un minuto esta página muestra si hay una versión nueva.')
                        ->send();
                } catch (ActualizacionException $e) {
                    Notification::make()->danger()->title('No se pudo buscar')->body($e->getMessage())->send();
                }
            });
    }

    public function instalarAction(): Action
    {
        return Action::make('instalar')
            ->label('Instalar ahora')
            ->icon('heroicon-m-arrow-down-tray')
            ->hidden(fn (): bool => $this->instalando || app(ActualizadorDeLaTienda::class)->versionNueva() === null)
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-arrow-path-rounded-square')
            ->modalHeading('Instalar la versión nueva')
            ->modalDescription('El sistema se detiene unos 2 minutos y vuelve solo. Antes se hace un respaldo; si algo falla, vuelve sola a la versión de ahora.')
            ->modalSubmitActionLabel('Sí, instalar ahora')
            ->action(function (): void {
                try {
                    app(ActualizadorDeLaTienda::class)->instalarAhora();
                } catch (ActualizacionException $e) {
                    Notification::make()->danger()->title('No se instaló')->body($e->getMessage())->persistent()->send();

                    return;
                }

                $this->instalando = true;
            });
    }
}
