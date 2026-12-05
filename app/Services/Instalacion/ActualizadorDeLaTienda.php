<?php

declare(strict_types=1);

namespace App\Services\Instalacion;

use App\Domain\Exceptions\ActualizacionException;
use App\Models\CajaSesion;
use Illuminate\Support\Facades\Process;

/**
 * El panel habla con el actualizador de Windows (5-dic-2026): "un botón que
 * diga Actualización y le dé Instalar ahora".
 *
 * La app NO instala nada ella misma: la instalación detiene Apache, que es
 * quien atiende esta misma página. Lo que hace es dejar un aviso
 * (instalar-ahora.txt) y lanzar la tarea "Olympo - Actualizador", que corre
 * como SYSTEM por fuera de Apache: baja, verifica la firma, instala y vuelve
 * sola a la anterior si algo falla (instalacion/windows/actualizador.ps1).
 *
 * El actualizador deja lo que sabe en estado.json; esta clase solo lo lee.
 */
final class ActualizadorDeLaTienda
{
    public const TAREA = 'Olympo - Actualizador';

    public const SIN_VERSION = '0000-00-00_0000';

    private const PATRON_VERSION = '/^\d{4}-\d{2}-\d{2}_\d{4}$/';

    public function carpeta(): string
    {
        $carpeta = config('pos.actualizaciones.carpeta');

        return is_string($carpeta) && $carpeta !== ''
            ? $carpeta
            : dirname(base_path()).DIRECTORY_SEPARATOR.'actualizaciones';
    }

    public function versionInstalada(): string
    {
        $archivo = base_path('VERSION');
        $version = is_file($archivo) ? trim((string) file_get_contents($archivo)) : '';

        return preg_match(self::PATRON_VERSION, $version) === 1 ? $version : self::SIN_VERSION;
    }

    /**
     * Lo último que vio el actualizador. Null si todavía no corrió nunca.
     *
     * @return array{revisado: string, disponible: ?string, lista: bool, mensaje: string}|null
     */
    public function estado(): ?array
    {
        $archivo = $this->carpeta().DIRECTORY_SEPARATOR.'estado.json';

        if (! is_file($archivo)) {
            return null;
        }

        // PowerShell 5.1 escribe UTF-8 CON BOM, y json_decode no lo acepta.
        $datos = json_decode(ltrim((string) file_get_contents($archivo), "\xEF\xBB\xBF"), true);

        if (! is_array($datos)) {
            return null;
        }

        $disponible = is_string($datos['disponible'] ?? null) && preg_match(self::PATRON_VERSION, $datos['disponible']) === 1
            ? $datos['disponible']
            : null;

        return [
            'revisado'   => is_string($datos['revisado'] ?? null) ? $datos['revisado'] : '',
            'disponible' => $disponible,
            'lista'      => ($datos['lista'] ?? false) === true,
            'mensaje'    => is_string($datos['mensaje'] ?? null) ? $datos['mensaje'] : '',
        ];
    }

    /**
     * La versión publicada, si es más nueva que la instalada.
     */
    public function versionNueva(): ?string
    {
        $disponible = $this->estado()['disponible'] ?? null;

        return $disponible !== null && strcmp($disponible, $this->versionInstalada()) > 0
            ? $disponible
            : null;
    }

    public function hayTurnoAbierto(): bool
    {
        return CajaSesion::query()->abiertas()->exists();
    }

    /**
     * Revisar ya si hay versión nueva (y bajarla), sin instalarla.
     */
    public function buscar(): void
    {
        $this->lanzarTarea();
    }

    /**
     * Instalar ya la versión nueva. Con un turno abierto NO: hay una cajera
     * que puede estar cobrando (la misma regla que pos:puede-actualizar).
     */
    public function instalarAhora(): void
    {
        if ($this->hayTurnoAbierto()) {
            throw ActualizacionException::turnoAbierto();
        }

        if ($this->versionNueva() === null) {
            throw ActualizacionException::sinVersionNueva();
        }

        $carpeta = $this->carpeta();

        if (! is_dir($carpeta) && ! mkdir($carpeta, 0775, true) && ! is_dir($carpeta)) {
            throw ActualizacionException::sinCarpeta($carpeta);
        }

        file_put_contents($carpeta.DIRECTORY_SEPARATOR.'instalar-ahora.txt', 'Pedido desde el panel '.now()->format('Y-m-d H:i').PHP_EOL);

        $this->lanzarTarea();
    }

    private function lanzarTarea(): void
    {
        $resultado = Process::timeout(30)->run(['schtasks', '/Run', '/TN', self::TAREA]);

        if ($resultado->failed()) {
            throw ActualizacionException::sinTarea();
        }
    }
}
