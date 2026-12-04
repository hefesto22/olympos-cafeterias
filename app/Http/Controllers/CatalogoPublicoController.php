<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Tienda;
use App\Services\Catalogo\ArmarMenuPublicoService;
use App\Services\Catalogo\GenerarQrService;
use App\Support\Negocio;
use Illuminate\Http\Response;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Vitrina pública — el menú digital (§8.6 · §9.G).
 *
 * SOLO LECTURA (§9.G.11). Sin sesión, sin Livewire, sin Filament (§9.G.5):
 * lo abren desconocidos desde un enlace de WhatsApp y no debe poder tumbar el
 * panel donde está trabajando la cajera.
 */
class CatalogoPublicoController extends Controller
{
    public function __construct(private readonly ArmarMenuPublicoService $menu) {}

    public function menu(Tienda $tienda): View
    {
        /*
         * El gate está acá, no en la vista. Una tienda inactiva o con el
         * catálogo apagado responde 404, no una página vacía: no confirmamos
         * que el slug existe.
         */
        if (! $tienda->activa || ! $tienda->catalogo_activo) {
            throw new NotFoundHttpException;
        }

        return view('catalogo.menu', [
            'menu'      => $this->menu->paraTienda($tienda),
            'indexable' => $tienda->indexable,
            // «menú» o «catálogo» según el negocio (config/pos.php).
            'catalogo' => Negocio::actual()->texto('catalogo'),
        ]);
    }

    /**
     * Hoja imprimible con el QR del menú (§9.G.9).
     *
     * Va detrás de `auth`: la genera la dueña desde el panel para pegarla en
     * la puerta. No es parte de la vitrina pública.
     */
    public function qr(Tienda $tienda, GenerarQrService $generador): View
    {
        $url = route('catalogo.menu', $tienda);

        return view('catalogo.qr', [
            'tienda'   => $tienda,
            'url'      => $url,
            'catalogo' => Negocio::actual()->texto('catalogo'),
            // 520 px: el SVG es vectorial y escala solo, pero un viewBox
            // generoso evita que el navegador lo suavice al imprimir.
            'qr' => $generador->svg($url, 520),
        ]);
    }

    /**
     * robots.txt dinámico (§9.G.10).
     *
     * "Hay dueñas que quieren aparecer en Google y dueñas que no quieren que
     * la competencia les copie precios. Es un toggle, no una decisión nuestra."
     *
     * El panel se bloquea SIEMPRE: no tiene nada que hacer en un buscador.
     */
    public function robots(): Response
    {
        $permitidos = Tienda::query()
            ->where('activa', true)
            ->where('catalogo_activo', true)
            ->where('indexable', true)
            ->pluck('slug');

        $lineas = ['User-agent: *'];

        foreach ($permitidos as $slug) {
            $lineas[] = "Allow: /catalogo/{$slug}";
        }

        // Todo lo demás fuera, incluido el panel entero.
        $lineas[] = 'Disallow: /';

        return response(implode("\n", $lineas)."\n", 200)
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }
}
