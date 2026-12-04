<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\NegocioException;
use App\Services\Configuracion\CambiarNegocioService;
use App\Support\Negocio;
use BackedEnum;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Sistema → Tipo de negocio (13-oct-2026).
 *
 * Mauricio: "el admin debería poder cambiarlo desde el panel si quisiera y
 * no desde terminal". Hace lo mismo que `php artisan pos:instalar`: los dos
 * pasan por CambiarNegocioService, la única puerta.
 *
 * SOLO super_admin. Cambiar el negocio cambia qué módulos existen y cómo
 * cobra la caja de TODAS las sucursales: no es una decisión de la encargada
 * ni de la dueña a media jornada. Por eso no lleva permiso de Shield (está
 * excluida en config/filament-shield.php): un permiso asignable desde la UI
 * de roles abriría la puerta que este canAccess() cierra.
 */
class TipoDeNegocioPage extends Page
{
    protected string $view = 'filament.pages.tipo-de-negocio';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?string $slug = 'tipo-de-negocio';

    public function getTitle(): string
    {
        return 'Tipo de negocio';
    }

    public function getSubheading(): string
    {
        return 'Para qué negocio es esta instalación. Cambia los módulos del menú y la forma de cobrar; no borra productos ni ventas.';
    }

    public static function getNavigationLabel(): string
    {
        return 'Tipo de negocio';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Sistema';
    }

    public static function getNavigationSort(): ?int
    {
        return 98;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && method_exists($user, 'hasRole')
            && $user->hasRole(Utils::getSuperAdminName());
    }

    /**
     * Una tarjeta por negocio de config/pos.php. Agregar la perfumería ahí la
     * hace aparecer acá sin tocar esta página (§1.1).
     *
     * @return list<array{clave: string, nombre: string, descripcion: string, icono: string, en_uso: bool, caja: string, rasgos: list<array{etiqueta: string, encendido: bool}>}>
     */
    public function negocios(): array
    {
        $actual = Negocio::actual()->clave();
        $tarjetas = [];

        foreach (Negocio::disponibles() as $clave) {
            $negocio = Negocio::de($clave);
            $preset = $negocio->presetTienda();

            $tarjetas[] = [
                'clave'       => $clave,
                'nombre'      => $negocio->nombre(),
                'descripcion' => $negocio->descripcion(),
                'icono'       => $negocio->icono(),
                'en_uso'      => $clave === $actual,
                'caja'        => $negocio->modoVentaPorDefecto()->etiqueta(),
                'rasgos'      => [
                    ['etiqueta' => 'Inventario por entradas', 'encendido' => $negocio->usa('inventario')],
                    ['etiqueta' => 'Registro de gastos', 'encendido' => $negocio->usa('gastos')],
                    ['etiqueta' => 'Extras por producto (leche, shot…)', 'encendido' => $negocio->usa('modificadores')],
                    ['etiqueta' => 'Factura o recibo, venta por venta', 'encendido' => ($preset['factura_a_pedido'] ?? false) === true],
                    ['etiqueta' => 'Vende aunque el sistema diga 0', 'encendido' => ($preset['permitir_existencia_negativa'] ?? false) === true],
                    ['etiqueta' => $negocio->textoTitulo('catalogo_digital').' público', 'encendido' => ($preset['catalogo_activo'] ?? false) === true],
                ],
            ];
        }

        return $tarjetas;
    }

    public function usarAction(): Action
    {
        return Action::make('usar')
            ->label('Usar este negocio')
            ->icon('heroicon-m-arrow-path')
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-building-storefront')
            ->modalWidth(Width::Large)
            ->modalHeading(fn (array $arguments): string => 'Cambiar a '.$this->nombreDe($arguments))
            ->modalDescription('Se siembran sus categorías y unidades, y el menú del panel muestra los módulos de este negocio. Los productos, las ventas y las existencias que ya hay se quedan como están.')
            ->modalSubmitActionLabel('Sí, cambiar')
            ->schema([
                Toggle::make('configurar_tiendas')
                    ->label('Dejar las tiendas con los valores de este negocio')
                    ->helperText('Forma de cobrar, vitrina pública, venta sin existencia y factura a pedido. Apagalo si ya los ajustaste a mano en Configuración → Tiendas y no querés perderlos.')
                    ->default(true),
            ])
            ->action(function (array $arguments, array $data, CambiarNegocioService $servicio): void {
                $clave = $arguments['negocio'] ?? null;

                if (! is_string($clave)) {
                    return;
                }

                try {
                    $negocio = $servicio->cambiar($clave, configurarTiendas: (bool) ($data['configurar_tiendas'] ?? true));
                } catch (NegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title("Listo: ahora es {$negocio->nombre()}")
                    ->body('El menú del panel ya muestra sus módulos.')
                    ->success()
                    ->send();

                // Recarga completa: el menú lateral se dibuja en el servidor.
                $this->redirect(static::getUrl());
            });
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function nombreDe(array $arguments): string
    {
        $clave = $arguments['negocio'] ?? null;

        try {
            return is_string($clave) ? Negocio::de($clave)->nombre() : 'otro negocio';
        } catch (NegocioException) {
            return 'otro negocio';
        }
    }
}
