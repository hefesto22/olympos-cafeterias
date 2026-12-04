<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\Tienda;
use App\Services\Catalogo\GenerarQrService;
use App\Support\Negocio;
use BackedEnum;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/**
 * Página del menú digital: el enlace público y su QR imprimible (§9.G.9).
 *
 * "Enlace estable y QR imprimible desde el panel. La dueña lo va a pegar en
 * la puerta y a mandar por WhatsApp; si el enlace cambia, el adhesivo impreso
 * queda muerto."
 *
 * Es solo lectura: muestra lo que ya está configurado. Los toggles de la
 * tienda (catalogo_activo, publicar por defecto, indexable) todavía se manejan
 * por seeder — su Resource es lo siguiente del catálogo.
 */
class MenuDigitalPage extends Page
{
    /*
     * Cierra la página con su permiso de Shield: sin él, ni aparece en la
     * barra lateral ni responde por URL. Sin este trait, Filament deja entrar
     * a cualquiera que esté autenticado.
     */
    use HasPageShield;

    protected string $view = 'filament.pages.menu-digital';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    public function getTitle(): string
    {
        return Negocio::actual()->texto('catalogo_digital');
    }

    public static function getNavigationLabel(): string
    {
        return Negocio::actual()->texto('catalogo_digital');
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Catálogo';
    }

    public static function getNavigationSort(): ?int
    {
        return 2;
    }

    /**
     * Tiendas con la vitrina encendida, con su enlace y su QR ya renderizado.
     *
     * @return array<int, array{tienda: Tienda, url: string, qr: string}>
     */
    public function getVitrinas(): array
    {
        $generador = app(GenerarQrService::class);

        return Tienda::query()
            ->conCatalogo()
            ->orderBy('nombre')
            ->get()
            ->map(function (Tienda $tienda) use ($generador): array {
                $url = route('catalogo.menu', $tienda);

                return [
                    'tienda' => $tienda,
                    'url'    => $url,
                    // 220 px para la vista previa del panel; el imprimible se
                    // genera aparte y más grande.
                    'qr' => $generador->svg($url, 220),
                ];
            })
            ->all();
    }
}
