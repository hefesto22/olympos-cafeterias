<?php

declare(strict_types=1);

namespace App\Services\Catalogo;

use App\Models\Imagen;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Sincroniza las imágenes de una entidad con la lista que dejó el formulario.
 *
 * El FileUpload de Filament entrega un arreglo de rutas relativas al disco
 * `public`, ya convertidas a WebP por ImageOptimizer. Este servicio traduce
 * ese arreglo a filas de `imagenes`, en el orden en que la dueña las acomodó.
 *
 * ── Por qué el orden importa al escribir ─────────────────────────────────
 * Hay un índice único PARCIAL en la base: como máximo UNA imagen con
 * `es_principal = true` por entidad. Si se marca la nueva principal antes de
 * desmarcar la vieja, Postgres rechaza el INSERT. Por eso se apaga primero
 * todo y se enciende al final, dentro de la misma transacción.
 *
 * ── Los archivos huérfanos se borran del disco ───────────────────────────
 * Si solo se borra la fila, el WebP se queda ocupando espacio para siempre.
 * En un catálogo con fotos que la dueña reemplaza seguido, eso crece rápido
 * (Apéndice C: retención y tamaños de imagen).
 */
final class GuardarImagenesService
{
    /**
     * @param array<int, string> $rutas rutas relativas al disco public, en orden
     */
    public function sincronizar(Model $entidad, array $rutas, ?string $alt = null): void
    {
        $rutas = array_values(array_filter($rutas, static fn (mixed $r): bool => is_string($r) && $r !== ''));

        DB::transaction(function () use ($entidad, $rutas, $alt): void {
            foreach ($this->consulta($entidad)->get() as $imagen) {
                // 1 — Las que ya no están: fila y archivo. Solo borrar la fila
                //     deja el WebP ocupando disco para siempre (Apéndice C).
                if (! in_array($imagen->ruta, $rutas, true)) {
                    $this->borrarArchivo($imagen->ruta);
                    $imagen->delete();
                }
            }

            // 2 — Apagar TODAS las principales antes de tocar nada más: el
            //     índice único parcial no admite dos a la vez.
            $this->consulta($entidad)->update(['es_principal' => false]);

            // 3 — Crear o reordenar según la posición en el arreglo.
            foreach ($rutas as $orden => $ruta) {
                /*
                 * A TRAVÉS DE LA RELACIÓN, nunca con Imagen::updateOrCreate().
                 * `imageable_type` e `imageable_id` no están en $fillable —y no
                 * deben estarlo—, así que un updateOrCreate estático las
                 * descarta por mass assignment y el INSERT sale sin ellas.
                 * La relación las asigna sola con setForeignAttributesForCreate().
                 */
                $entidad->morphMany(Imagen::class, 'imageable')->updateOrCreate(
                    ['ruta' => $ruta],
                    ['orden' => $orden, 'alt' => $alt, 'es_principal' => false],
                );
            }

            // 4 — La primera es la principal: la que sale en la tarjeta del
            //     menú y en la pantalla de venta.
            if ($rutas !== []) {
                $this->consulta($entidad)
                    ->where('ruta', $rutas[0])
                    ->update(['es_principal' => true]);
            }
        });
    }

    /**
     * Consulta base de las imágenes de una entidad.
     *
     * @return Builder<Imagen>
     */
    private function consulta(Model $entidad): Builder
    {
        return Imagen::query()
            ->where('imageable_type', $entidad->getMorphClass())
            ->where('imageable_id', $entidad->getKey());
    }

    /**
     * Las rutas de la lista de imágenes de una entidad, en orden.
     *
     * @return array<int, string>
     */
    public function rutasDe(Model $entidad): array
    {
        return $entidad->morphMany(Imagen::class, 'imageable')
            ->orderBy('orden')
            ->pluck('ruta')
            ->all();
    }

    private function borrarArchivo(string $ruta): void
    {
        $disco = Storage::disk('public');

        if ($disco->exists($ruta)) {
            $disco->delete($ruta);
        }
    }
}
