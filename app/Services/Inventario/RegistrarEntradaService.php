<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use App\Domain\Exceptions\InventarioException;
use App\Domain\Inventario\CostoDeEntrada;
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
use App\Support\Negocio;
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
 *
 * ── Descuento, flete e ISV (10-dic-2026) ─────────────────────────────────
 * Cada línea se escribe como viene en la factura: el costo de cada uno y el
 * descuento en lempiras. El flete se reparte según lo que vale cada línea, y
 * el costo que entra al kardex sale sin ISV si el negocio escribe los costos
 * con ISV. La cuenta es de `CostoDeEntrada`, la misma que ve la pantalla.
 *
 * El total de la entrada es lo pagado según la factura (la suma de los
 * importes). El que se escribió de la factura queda al lado, para ver si
 * cuadra; que no cuadre no frena el registro: la pantalla lo pregunta.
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
        ?string $flete = null,
        ?string $totalFactura = null,
    ): Entrada {
        if ($lineas === []) {
            throw InventarioException::entradaSinLineas();
        }

        $flete = self::monto($flete, 'flete') ?? '0.00';
        $totalFactura = self::monto($totalFactura, 'total de factura');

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

        $conIsv = Negocio::actual()->costoConIsv();
        $costos = CostoDeEntrada::calcular(array_map(static fn (array $l): array => [
            'cantidad'  => $l['cantidad'],
            'costo'     => $l['costo'],
            'descuento' => $l['descuento'],
            'tasa'      => (string) $l['variante']->tasa_isv,
        ], $normalizadas), $flete, $conIsv);

        if (! Dinero::esCero($flete) && Dinero::comparar($costos['importe'], '0') <= 0) {
            throw InventarioException::fleteSinValor();
        }

        return DB::transaction(function () use ($tienda, $usuario, $fecha, $normalizadas, $costos, $conIsv, $flete, $totalFactura, $proveedor, $documentoProveedor, $notas, $proveedorId): Entrada {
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
                // Lo pagado según la factura, con su descuento y sin el flete.
                'total'         => $costos['importe'],
                'flete'         => $flete,
                'total_factura' => $totalFactura,
            ]);

            $this->kardex->bloquear($tienda, array_column($normalizadas, 'variante'));

            foreach ($normalizadas as $i => ['variante' => $variante, 'cantidad' => $cantidad, 'costo' => $costo, 'descuento' => $descuento, 'vence' => $vence, 'lote' => $lote]) {
                $calculo = $costos['lineas'][$i];

                EntradaLinea::create([
                    'entrada_id'        => $entrada->id,
                    'variante_id'       => $variante->id,
                    'descripcion'       => trim($variante->producto->nombre.' '.($variante->nombre_variante ?? '')),
                    'cantidad'          => $cantidad,
                    'costo_factura'     => $costo,
                    'descuento'         => $descuento,
                    'importe'           => $calculo['importe'],
                    'flete'             => $calculo['flete'],
                    'tasa_isv'          => $conIsv ? (string) $variante->tasa_isv : null,
                    'costo_unitario'    => $calculo['costo_unitario'],
                    'subtotal'          => $calculo['subtotal'],
                    'fecha_vencimiento' => $vence?->toDateString(),
                    'lote'              => $lote,
                ]);

                $this->kardex->entrada($tienda, $variante, $cantidad, $calculo['costo_unitario'], $fecha, $usuario, $entrada, TipoMovimiento::Entrada, vence: $vence, lote: $lote);
            }

            return $entrada->refresh();
        });
    }

    /**
     * @return array{variante: Variante, cantidad: string, costo: string, descuento: string, vence: Carbon|null, lote: string|null}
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

        $costo = Dinero::redondear($costo, 4);
        $descuento = trim(str_replace(',', '.', $linea->descuento));
        $descuento = $descuento === '' ? '0' : $descuento;
        $bruto = Dinero::redondear(Dinero::multiplicar($cantidad, $costo));

        if (! is_numeric($descuento) || Dinero::esNegativo($descuento) || Dinero::comparar($descuento, $bruto) > 0) {
            throw InventarioException::descuentoInvalido($nombre, Dinero::formatear($bruto));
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
            'variante'  => $variante,
            'cantidad'  => $cantidad,
            'costo'     => $costo,
            'descuento' => Dinero::redondear($descuento),
            'vence'     => $vence,
            'lote'      => $vence === null ? null : self::limpio($linea->lote),
        ];
    }

    /**
     * Un monto de la factura (flete, total): vacío es null; si no, un número
     * en lempiras sin signo menos.
     */
    private static function monto(?string $texto, string $que): ?string
    {
        $texto = trim(str_replace(',', '.', (string) $texto));

        if ($texto === '') {
            return null;
        }

        if (! is_numeric($texto) || Dinero::esNegativo($texto)) {
            throw InventarioException::montoInvalido($que, $texto);
        }

        return Dinero::redondear($texto);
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
