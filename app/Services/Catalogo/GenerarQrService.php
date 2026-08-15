<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * Genera el QR del menú público (§9.G.9).
 *
 * ── Por qué SVG y no PNG ─────────────────────────────────────────────────
 * Este QR termina impreso y pegado en la puerta, en la mesa o en la caja. Un
 * PNG se pixela al ampliarlo y un QR pixelado es un QR que el celular no lee
 * a la primera. El SVG es vectorial: se imprime nítido a 3 cm o a 30 cm con
 * el mismo archivo. Es la misma razón por la que picqer genera SVG para las
 * etiquetas de código de barras (§6.2).
 *
 * BaconQrCode dibuja el SVG en PHP puro: no necesita ImageMagick ni GD, así
 * que funciona igual en la Mac y en un VPS pelado.
 *
 * ── Corrección de errores alta ───────────────────────────────────────────
 * Nivel H (30%): el código sigue siendo legible con casi un tercio del área
 * dañada. Un adhesivo en la puerta de una cafetería se raya, se moja y le
 * cae café encima.
 */
final class GenerarQrService
{
    /**
     * Devuelve el QR como SVG listo para incrustar en el HTML.
     *
     * @param positive-int $tamano lado en píxeles del viewBox
     */
    public function svg(string $contenido, int $tamano = 320): string
    {
        $writer = new Writer(
            new ImageRenderer(
                new RendererStyle($tamano, margin: 1),
                new SvgImageBackEnd,
            )
        );

        $svg = $writer->writeString($contenido);

        // BaconQrCode antepone la declaración XML, que rompe la validación
        // cuando el SVG se incrusta dentro de un documento HTML.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }
}
