<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pasa a mayúsculas lo que ya está cargado (6-dic-2026): "que todo sea en
 * mayúsculas, menos los códigos de barras".
 *
 * Desde el ajuste de la tienda, lo nuevo se guarda en mayúsculas solo
 * (GuardaEnMayusculas). Esto es para lo que se cargó antes: productos, sus
 * presentaciones y sabores, categorías, marcas, proveedores y clientes. Deja
 * el ajuste encendido.
 *
 * NO toca: códigos de barras, SKU, enlaces del catálogo, usuarios, ni lo ya
 * vendido (las ventas guardan el nombre como estaba ese día, §8.4).
 *
 * Antes: respaldo (instalacion/windows/respaldo.ps1). Se puede correr dos
 * veces: lo que ya está en mayúsculas no cambia.
 */
final class PasarAMayusculasCommand extends Command
{
    protected $signature = 'pos:mayusculas {--force : Sin preguntar}';

    protected $description = 'Pasa a mayúsculas los productos, sabores, categorías, marcas, proveedores y clientes ya cargados';

    /** @var array<string, array{0: string, 1: list<string>}> tabla => [qué es, columnas] */
    private const TABLAS = [
        'productos'        => ['Productos', ['nombre', 'descripcion']],
        'variantes'        => ['Presentaciones', ['nombre_variante']],
        'atributo_valores' => ['Sabores y presentaciones', ['valor']],
        'categorias'       => ['Categorías', ['nombre']],
        'marcas'           => ['Marcas', ['nombre']],
        'proveedores'      => ['Proveedores', ['nombre']],
        'clientes'         => ['Clientes', ['nombre']],
    ];

    public function handle(): int
    {
        $cambios = [];
        $resumen = [];

        foreach (self::TABLAS as $tabla => [$nombre, $columnas]) {
            $cambios[$tabla] = $this->cambiosDe($tabla, $columnas);
            $resumen[] = [$nombre, count($cambios[$tabla])];
        }

        $this->table(['Qué', 'Por pasar a mayúsculas'], $resumen);

        if (! $this->option('force') && ! $this->confirm('¿Pasar todo esto a mayúsculas? (antes hiciste el respaldo)')) {
            $this->info('No se cambió nada.');

            return self::SUCCESS;
        }

        $saltados = [];

        DB::transaction(function () use ($cambios, &$saltados): void {
            foreach ($cambios as $tabla => $filas) {
                foreach ($filas as $id => $valores) {
                    // «Caja» y «CAJA» del mismo atributo: no puede haber dos.
                    if ($tabla === 'atributo_valores' && $this->yaExiste((int) $id, (string) $valores['valor'])) {
                        $saltados[] = (string) $valores['valor'];

                        continue;
                    }

                    DB::table($tabla)->where('id', $id)->update($valores);
                }
            }

            DB::table('tiendas')->update(['mayusculas' => true]);
        });

        foreach ($saltados as $valor) {
            $this->warn("«{$valor}» ya existía en mayúsculas: el repetido se dejó como estaba.");
        }

        $this->info('Listo: todo en mayúsculas, y lo nuevo se guarda así. Los códigos de barras no se tocaron.');

        return self::SUCCESS;
    }

    /**
     * Las filas que cambian, con lo que queda: [id => [columna => VALOR]].
     *
     * @param list<string> $columnas
     *
     * @return array<int, array<string, string>>
     */
    private function cambiosDe(string $tabla, array $columnas): array
    {
        $cambios = [];

        DB::table($tabla)->select(['id', ...$columnas])->orderBy('id')->chunk(500, function ($filas) use ($columnas, &$cambios): void {
            foreach ($filas as $fila) {
                foreach ($columnas as $columna) {
                    $actual = $fila->{$columna} ?? null;

                    if (! is_string($actual)) {
                        continue;
                    }

                    $mayusculas = mb_strtoupper($actual, 'UTF-8');

                    if ($mayusculas !== $actual) {
                        $cambios[(int) $fila->id][$columna] = $mayusculas;
                    }
                }
            }
        });

        return $cambios;
    }

    private function yaExiste(int $id, string $valor): bool
    {
        $atributo = DB::table('atributo_valores')->where('id', $id)->value('atributo_id');

        return DB::table('atributo_valores')
            ->where('atributo_id', $atributo)
            ->where('id', '!=', $id)
            ->where('valor', $valor)
            ->exists();
    }
}
