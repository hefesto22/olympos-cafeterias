<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\LineaDeEntrada;
use App\Enums\EstadoEntrada;
use App\Enums\TipoCorrelativo;
use App\Enums\TipoMovimiento;
use App\Models\Entrada;
use App\Models\EntradaLinea;
use App\Models\Proveedor;
use App\Models\Tienda;
use App\Models\User;
use App\Models\Variante;
use App\Services\Venta\SiguienteCorrelativoService;
use App\Support\Cantidad;
use App\Support\Dinero;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Registra lo que llegó en el camión (13-oct-2026). ÚNICA PUERTA de las
 * entradas (§11).
 *
 * "Solo entradas": sin orden de compra ni catálogo de proveedores. Se anota
 * qué llegó, cuánto costó y contra qué factura, y la existencia sube.
 *
 * El precio de venta NO se toca acá: lo pone la dueña en cada producto. Lo que
 * sí cambia es el costo promedio, y con él el margen de las próximas ventas.
 *
 * Todo o nada: la entrada, sus líneas, el número y los movimientos del kardex
 * se escriben en una sola transacción. Una entrada con la mitad de sus líneas
 * en el inventario es peor que ninguna (§15, importación parcial).
 */
final class RegistrarEntradaService
{
    public function __construct(
        private readonly KardexService $kardex,
        private readonly SiguienteCorrelativoService $correlativos,
    ) {}

    /**
     * @param array<int, LineaDeEntrada> $lineas
     */
    public function registrar(
        Tienda $tienda,
        User $usuario,
        Carbon $fecha,
        array $lineas,
        ?string $proveedor = null,
        ?string $documentoProveedor = null,
        ?string $notas = null,
        ?int $proveedorId = null,
    ): Entrada {
        if ($lineas === []) {
            throw InventarioException::entradaSinLineas();
        }

        $variantes = Variante::query()
            ->with(['base', 'producto:id,nombre,unidad_id,controla_vencimiento', 'producto.unidad:id,permite_fraccion'])
            ->findMany(array_map(static fn (LineaDeEntrada $l): int => $l->varianteId, $lineas))
            ->keyBy('id');

        $normalizadas = [];

        foreach ($lineas as $linea) {
            /** @var Variante|null $variante */
            $variante = $variantes->get($linea->varianteId);

            if (! $variante instanceof Variante) {
                throw InventarioException::cantidadInvalida((string) $linea->varianteId);
            }

            $normalizadas[] = $this->validar($variante, $linea);
        }

        return DB::transaction(function () use ($tienda, $usuario, $fecha, $normalizadas, $proveedor, $documentoProveedor, $notas, $proveedorId): Entrada {
            $deCatalogo = $this->proveedorDe($proveedorId, $proveedor);

            $entrada = Entrada::create([
                'tienda_id'       => $tienda->id,
                'numero'          => $this->correlativos->tomar($tienda, TipoCorrelativo::Compra),
                'fecha_operacion' => $fecha->toDateString(),
                'proveedor_id'    => $deCatalogo?->id,
                // Snapshot del nombre (§8.4): corregirlo mañana en el catálogo
                // no reescribe lo que decía el papel de hoy.
                'proveedor'           => $deCatalogo === null ? null : $deCatalogo->nombre,
                'documento_proveedor' => self::limpio($documentoProveedor),
                'notas'               => self::limpio($notas),
                'estado'              => EstadoEntrada::Registrada,
                'usuario_id'          => $usuario->id,
                'total'               => '0',
            ]);

            $this->kardex->bloquear($tienda, array_column($normalizadas, 'variante'));

            $total = Dinero::n(0);

            foreach ($normalizadas as ['variante' => $variante, 'cantidad' => $cantidad, 'costo' => $costo, 'vence' => $vence, 'lote' => $lote]) {
                $subtotal = Dinero::redondear(Dinero::multiplicar($cantidad, $costo));

                EntradaLinea::create([
                    'entrada_id'        => $entrada->id,
                    'variante_id'       => $variante->id,
                    'descripcion'       => trim($variante->producto->nombre.' '.($variante->nombre_variante ?? '')),
                    'cantidad'          => $cantidad,
                    'costo_unitario'    => $costo,
                    'subtotal'          => $subtotal,
                    'fecha_vencimiento' => $vence?->toDateString(),
                    'lote'              => $lote,
                ]);

                $this->kardex->entrada($tienda, $variante, $cantidad, $costo, $fecha, $usuario, $entrada, TipoMovimiento::Entrada, vence: $vence, lote: $lote);

                $total = Dinero::sumar($total, $subtotal);
            }

            $entrada->update(['total' => Dinero::redondear($total)]);

            return $entrada->refresh();
        });
    }

    /**
     * @return array{variante: Variante, cantidad: string, costo: string, vence: Carbon|null, lote: string|null}
     */
    private function validar(Variante $variante, LineaDeEntrada $linea): array
    {
        $nombre = trim($variante->producto->nombre.' '.($variante->nombre_variante ?? ''));

        if (! $variante->varianteDeExistencia()->controla_existencia) {
            throw InventarioException::noLlevaInventario($nombre);
        }

        $cantidad = Cantidad::leer($linea->cantidad);

        if ($cantidad === null) {
            throw InventarioException::cantidadInvalida($linea->cantidad);
        }

        // Diez fardos y medio no llegan en un camión; diez libras y media sí.
        if (Cantidad::tieneDecimales($cantidad) && ! ($variante->producto->unidad->permite_fraccion ?? false)) {
            throw InventarioException::cantidadInvalida(Cantidad::formatear($cantidad).' de «'.$nombre.'»');
        }

        $costo = trim(str_replace(',', '.', $linea->costoUnitario));

        if (! is_numeric($costo) || Dinero::esNegativo($costo)) {
            throw InventarioException::cantidadInvalida($linea->costoUnitario);
        }

        /*
         * Vencimiento (4-dic-2026): obligatorio si el producto lo controla, y
         * no se recibe mercadería ya vencida. Si no lo controla, se ignora:
         * una fecha suelta sin lote no sirve para nada.
         */
        $vence = null;

        if ($variante->producto->controla_vencimiento) {
            $texto = trim((string) $linea->vence);

            if ($texto === '') {
                throw InventarioException::sinVencimiento($nombre);
            }

            try {
                $vence = Carbon::parse($texto)->startOfDay();
            } catch (Throwable) {
                throw InventarioException::sinVencimiento($nombre);
            }

            if ($vence->lt(Carbon::today())) {
                throw InventarioException::yaVencido($nombre, $vence->format('d/m/Y'));
            }
        }

        return [
            'variante' => $variante,
            'cantidad' => $cantidad,
            'costo'    => Dinero::redondear($costo, 4),
            'vence'    => $vence,
            'lote'     => $vence === null ? null : self::limpio($linea->lote),
        ];
    }

    private static function limpio(?string $texto): ?string
    {
        $texto = trim((string) $texto);

        return $texto === '' ? null : $texto;
    }

    /**
     * El proveedor del catálogo (3-dic-2026). Elegido de la lista, por id; o
     * escrito a mano, por nombre: el que ya existe con ese nombre, o uno
     * nuevo. Así ninguna compra queda fuera del historial de su proveedor.
     */
    private function proveedorDe(?int $id, ?string $nombre): ?Proveedor
    {
        if ($id !== null) {
            return Proveedor::query()->findOrFail($id);
        }

        $nombre = self::limpio($nombre);

        return $nombre === null ? null : Proveedor::delNombre($nombre);
    }
}
