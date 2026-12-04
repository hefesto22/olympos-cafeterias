<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Pages\Escritorio;
use App\Models\BrandingSetting;
use App\Models\Tienda;
use App\Support\EspejoDeConsulta;
use App\Support\Negocio;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Illuminate\View\View;
use Throwable;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            // Path '/' = panel en la raíz. URLs limpias: /, /login, /dashboard, /users.
            // El sistema es 100% panel admin, sin frontend público (decisión de la plantilla).
            ->path('/')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login()
            ->profile()
            // ── Branding dinámico desde BrandingSetting ─────────────────────
            // Cada proyecto que herede la plantilla configura su logo,
            // favicon y color desde el panel sin tocar código.
            ->brandName(fn (): string => env('APP_BRAND_NAME', config('app.name', 'Olympo')))
            // Sin logo subido, la marca es el nombre de la tienda con el sello
            // del negocio (resources/views/filament/marca.blade.php).
            ->brandLogo(fn (): string|View => self::brandingValue('logoUrl') ?? self::marcaDeLaTienda())
            ->darkModeBrandLogo(fn (): ?string => self::brandingValue('logoUrl'))
            ->brandLogoHeight('2.5rem')
            ->favicon(fn (): ?string => self::brandingValue('faviconUrl'))
            // 14-oct-2026: tema propio (resources/css/filament/admin/theme.css).
            // Neutros pizarra en vez del zinc de fábrica, y Manrope con cifras
            // tabulares para que las columnas de lempiras se lean alineadas.
            ->colors([
                'primary' => self::primaryColorPalette(),
                'gray'    => Color::Slate,
            ])
            ->font('Manrope')
            // El orden del menú es el del día de trabajo: vender, recibir
            // mercadería, el catálogo, y la configuración al fondo.
            ->navigationGroups([
                'Operación',
                'Inventario',
                'Catálogo',
                'Configuración',
                'Administración',
                'Sistema',
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                /*
                 * Reemplaza a la portada genérica de Filament: el Escritorio
                 * fija QUÉ widgets van y en qué orden. Con el descubrimiento
                 * automático, uno nuevo aparece donde caiga y el orden —que
                 * acá es el mensaje— deja de significar algo.
                 */
                Escritorio::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->plugins([
                // Sin esto el menú decía «Filament Shield»: el nombre del
                // paquete a la vista de la dueña.
                FilamentShieldPlugin::make()
                    ->navigationGroup('Administración')
                    ->navigationLabel('Roles y permisos')
                    ->navigationSort(2),
            ])
            /*
             * Impresión sin salir de la pantalla: cualquier pantalla dispara
             * `imprimir-documento` con una URL y este bloque la carga en un
             * marco oculto que se manda a imprimir solo. Va acá, en el panel,
             * para no repetirlo en cada vista.
             */
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn (): View => view('filament.imprimir-documento'),
            )
            /*
             * Copia de consulta en la nube (4-dic-2026): una franja arriba que
             * dice que es una copia y de cuándo es el último dato. Sin ella, la
             * dueña podría creer que lo que ve es la caja en vivo.
             */
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => EspejoDeConsulta::activo() ? view('filament.espejo-aviso')->render() : '',
            )
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->sidebarCollapsibleOnDesktop();
    }

    /**
     * Lee un atributo del singleton BrandingSetting con tolerancia a errores.
     *
     * Si la migración aún no se ha corrido (por ejemplo, durante el primer
     * `migrate` del setup), evitamos que Filament muera intentando leer
     * la tabla. En ese caso retornamos null y Filament usa su default.
     */
    private static function brandingValue(string $atributo): ?string
    {
        try {
            $valor = BrandingSetting::current()->{$atributo} ?? null;

            return is_string($valor) && $valor !== '' ? $valor : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * La marca cuando no hay logo: nombre de la tienda y sello del negocio.
     * Tolerante a errores por la misma razón que brandingValue(): durante el
     * primer `migrate` las tablas todavía no existen.
     */
    private static function marcaDeLaTienda(): View
    {
        try {
            $nombre = Tienda::query()->activas()->orderBy('id')->value('nombre');
            $icono = Negocio::actual()->icono();
        } catch (Throwable) {
            $nombre = null;
            $icono = 'heroicon-o-building-storefront';
        }

        return view('filament.marca', [
            'nombre' => is_string($nombre) && $nombre !== '' ? $nombre : (string) config('app.name', 'Olympo POS'),
            'icono'  => $icono,
        ]);
    }

    /**
     * Genera la paleta de colores para Filament a partir del color
     * primario configurado en BrandingSetting. Si falla, usa Amber.
     *
     * @return array<int|string, string>
     */
    private static function primaryColorPalette(): array
    {
        try {
            $hex = BrandingSetting::current()->primary_color;

            if (is_string($hex) && preg_match('/^#[0-9a-f]{6}$/i', $hex) === 1) {
                return Color::hex($hex);
            }
        } catch (Throwable) {
            // Tabla aún no migrada; usamos default.
        }

        return Color::Amber;
    }
}
