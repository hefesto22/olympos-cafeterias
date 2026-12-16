<?php

declare(strict_types=1);

namespace App\Services\Venta;

use App\Domain\Exceptions\VentaException;
use App\Models\CajaSesion;
use App\Models\Carrito;
use App\Models\CuentaEnEspera;
use App\Models\Tienda;
use App\Models\User;
use App\Support\Dinero;
use App\Support\LineasDeCarrito;
use App\Support\Mayusculas;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * CUENTAS EN ESPERA (15-dic-2026): "que se pueda marcar como cuenta en espera
 * y se le puedan ir agregando cosas".
 *
 * La cuenta se MUEVE, no se copia: al ponerla en espera, lo de la pantalla
 * pasa a la lista y la caja queda libre; al retomarla, pasa de la lista a la
 * pantalla. Nunca está en los dos lados, así que dos cajas no pueden cobrar
 * la misma cuenta (la segunda ya no la encuentra).
 *
 * No es una venta: no consume número ni mueve inventario o dinero. Los
 * precios quedan como se le dijeron a la clienta, igual que el carrito
 * recuperado (§8.4); la existencia se revisa al cobrar.
 */
final class CuentasEnEsperaService
{
    public function __construct(
        private readonly CarritoService $carrito,
        private readonly CalculadoraDeVenta $calculadora,
    ) {}

    /**
     * Las de la tienda, la más vieja primero.
     *
     * @return Collection<int, CuentaEnEspera>
     */
    public function de(Tienda $tienda): Collection
    {
        return CuentaEnEspera::query()
            ->where('tienda_id', $tienda->id)
            ->orderBy('desde')
            ->orderBy('id')
            ->get();
    }

    /**
     * Lo que está en pantalla queda a nombre de alguien. Si ya hay una cuenta
     * con ese nombre, se le agrega: es la misma persona juntando más cosas.
     *
     * @param array<int, array<string, mixed>> $lineas
     */
    public function poner(CajaSesion $sesion, User $usuario, array $lineas, string $nombre, ?Carbon $desde = null): CuentaEnEspera
    {
        $nombre = self::nombre($nombre);

        if ($nombre === '') {
            throw VentaException::cuentaSinNombre();
        }

        if ($lineas === []) {
            throw VentaException::cuentaVacia();
        }

        return DB::transaction(function () use ($sesion, $usuario, $lineas, $nombre, $desde): CuentaEnEspera {
            $existente = CuentaEnEspera::query()
                ->where('tienda_id', $sesion->tienda_id)
                ->whereRaw('lower(nombre) = lower(?)', [$nombre])
                ->lockForUpdate()
                ->first();

            if ($existente instanceof CuentaEnEspera) {
                $todas = array_values([...$existente->lineas, ...$lineas]);
                $existente->update([
                    'lineas'          => $todas,
                    'total'           => $this->total($todas),
                    'desde'           => $desde instanceof Carbon && $desde->lt($existente->desde) ? $desde : $existente->desde,
                    'actualizada_por' => $usuario->id,
                ]);
                $cuenta = $existente;
            } else {
                $cuenta = CuentaEnEspera::create([
                    'tienda_id'       => $sesion->tienda_id,
                    'nombre'          => $nombre,
                    'lineas'          => array_values($lineas),
                    'total'           => $this->total($lineas),
                    'desde'           => $desde ?? Carbon::now(),
                    'creada_por'      => $usuario->id,
                    'actualizada_por' => $usuario->id,
                ]);
            }

            // La pantalla queda libre para la siguiente.
            $this->carrito->descartar($sesion);

            return $cuenta->refresh();
        });
    }

    /**
     * La cuenta pasa a la pantalla. Null si ya no está: la retomó otra caja o
     * se cobró.
     *
     * @return array{lineas: array<int, array<string, mixed>>, nombre: string, desde: Carbon}|null
     */
    public function retomar(CajaSesion $sesion, User $usuario, int $cuentaId): ?array
    {
        return DB::transaction(function () use ($sesion, $usuario, $cuentaId): ?array {
            $cuenta = CuentaEnEspera::query()
                ->where('tienda_id', $sesion->tienda_id)
                ->lockForUpdate()
                ->find($cuentaId);

            if (! $cuenta instanceof CuentaEnEspera) {
                return null;
            }

            if ($this->carrito->recuperar($sesion) !== []) {
                throw VentaException::pantallaOcupada();
            }

            $lineas = $this->carrito->vendibles($cuenta->lineas);
            $this->carrito->ponerCuenta($sesion, $usuario, $lineas, $cuenta->nombre, $cuenta->desde);
            $cuenta->delete();

            return ['lineas' => $lineas, 'nombre' => $cuenta->nombre, 'desde' => $cuenta->desde];
        });
    }

    /**
     * La clienta no volvió. No hay dinero ni inventario de por medio, pero
     * queda en la bitácora quién la borró y qué tenía.
     */
    public function descartar(Tienda $tienda, User $usuario, int $cuentaId): bool
    {
        return DB::transaction(function () use ($tienda, $usuario, $cuentaId): bool {
            $cuenta = CuentaEnEspera::query()
                ->where('tienda_id', $tienda->id)
                ->lockForUpdate()
                ->find($cuentaId);

            if (! $cuenta instanceof CuentaEnEspera) {
                return false;
            }

            activity('cuentas_en_espera')
                ->causedBy($usuario)
                ->withProperties([
                    'nombre'    => $cuenta->nombre,
                    'total'     => Dinero::redondear($cuenta->total),
                    'productos' => count($cuenta->lineas),
                    'desde'     => $cuenta->desde->toDateTimeString(),
                ])
                ->log('Cuenta en espera descartada');

            $cuenta->delete();

            return true;
        });
    }

    /**
     * Al cerrar el turno: la cuenta retomada y no cobrada vuelve a la lista,
     * con su nombre. Sin esto, cerrar caja con una cuenta en pantalla la
     * perdería.
     */
    public function devolverAlCerrar(CajaSesion $sesion): void
    {
        $carrito = Carrito::query()->where('caja_sesion_id', $sesion->id)->lockForUpdate()->first();

        if (! $carrito instanceof Carrito || $carrito->cuenta_nombre === null) {
            return;
        }

        $lineas = $this->carrito->vendibles($carrito->lineas);
        $usuario = User::query()->find($carrito->actualizado_por ?? $sesion->usuario_id) ?? $sesion->usuario;

        if ($lineas === []) {
            $this->carrito->descartar($sesion);

            return;
        }

        $this->poner($sesion, $usuario, $lineas, $carrito->cuenta_nombre, $carrito->cuenta_desde);
    }

    /**
     * @param array<int, array<string, mixed>> $lineas
     */
    private function total(array $lineas): string
    {
        return $this->calculadora->calcular(LineasDeCarrito::aDominio($lineas))->total;
    }

    /** «doña   maría » → «DOÑA MARÍA» si la tienda va en mayúsculas. */
    private static function nombre(string $nombre): string
    {
        $limpio = trim((string) preg_replace('/\s+/u', ' ', $nombre));

        return mb_substr((string) Mayusculas::aplicar($limpio), 0, 80);
    }
}
