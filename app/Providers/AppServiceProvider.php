<?php

declare(strict_types=1);

namespace App\Providers;

use App\Listeners\RecordUserLogin;
use App\Models\Categoria;
use App\Models\GrupoModificador;
use App\Models\Imagen;
use App\Models\Modificador;
use App\Models\Producto;
use App\Models\Tienda;
use App\Models\Variante;
use App\Observers\CatalogoObserver;
use App\Policies\ActivityPolicy;
use App\Support\EspejoDeConsulta;
use App\Support\NegocioGuardado;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Support\Facades\FilamentView;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // El tipo de negocio guardado se lee una vez por request (NegocioGuardado).
        $this->app->scoped(NegocioGuardado::class);
    }

    public function boot(): void
    {
        // ─── Localización global ────────────────────────────────────────
        // Carbon usa el locale para diffForHumans, translatedFormat, etc.
        // Sin esto, las fechas mostrarán "Monday April 26 2026" en vez
        // de "lunes 26 de abril de 2026".
        $locale = (string) config('app.locale', 'es');
        Carbon::setLocale($locale);
        CarbonImmutable::setLocale($locale);

        // setlocale() afecta a strftime() y formatos del sistema PHP.
        // Útil cuando código legacy usa estas funciones.
        @setlocale(LC_TIME, 'es_HN.UTF-8', 'es_ES.UTF-8', 'es_ES', 'es');
        @setlocale(LC_MONETARY, 'es_HN.UTF-8', 'es_ES.UTF-8', 'es_ES', 'es');

        // ─── Filament: forzar locale español al renderizar el panel ─────
        // Garantiza que mensajes, validaciones y acciones de Filament
        // siempre estén en español, sin importar el header Accept-Language
        // del browser del usuario.
        FilamentView::registerRenderHook(
            'panels::body.start',
            fn (): string => '',
        );
        // El locale se setea automáticamente al servir Filament.
        Filament::serving(function (): void {
            app()->setLocale((string) config('app.locale', 'es'));
        });

        // ─── Eventos ────────────────────────────────────────────────────
        // En la copia de consulta el listener no escribe (lo decide él mismo).
        Event::listen(Login::class, RecordUserLogin::class);

        // ─── Copia de consulta en la nube (4-dic-2026) ──────────────────
        // Todo lo que no sea VER se niega. La base lo garantiza igual (el
        // usuario de la app solo tiene SELECT); esto es para que los botones
        // no aparezcan en vez de reventar al tocarlos.
        Gate::before(static function (mixed $usuario, string $habilidad): ?bool {
            if (! config('pos.espejo')) {
                return null;
            }

            return EspejoDeConsulta::permite($habilidad) ? null : false;
        });

        // ─── La bitácora tiene dueña (5-dic-2026) ───────────────────────
        // Activity es de Spatie: Laravel no descubre App\Policies\ActivityPolicy
        // solo (busca la policy junto al modelo). Sin registrarla, "Registros
        // de actividad" quedaba abierto a cualquier usuario del panel —con
        // los cambios de precio y de costo adentro—.
        Gate::policy(Activity::class, ActivityPolicy::class);

        // ─── Cache del menú público ─────────────────────────────────────
        // §9.G.6: invalidación por evento, no por TTL ciego. Un menú con
        // precios viejos genera un reclamo en el mostrador.
        foreach ([Producto::class, Variante::class, Imagen::class, Categoria::class,
            Modificador::class, GrupoModificador::class, Tienda::class] as $modelo) {
            $modelo::observe(CatalogoObserver::class);
        }
    }
}
