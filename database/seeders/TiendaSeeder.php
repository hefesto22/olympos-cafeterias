<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\TipoCorrelativo;
use App\Models\Tienda;
use App\Services\Venta\SiguienteCorrelativoService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Crea la sucursal principal de la instalación.
 *
 * NO es específico de rubro: toda instalación necesita al menos una tienda,
 * sea cafetería o perfumería. Por eso vive en DatabaseSeeder y no en un perfil.
 *
 * Los datos salen del .env para que instalar un cliente nuevo sea editar
 * variables, no editar código:
 *   TIENDA_CODIGO, TIENDA_NOMBRE, TIENDA_RTN, TIENDA_TELEFONO,
 *   TIENDA_WHATSAPP, TIENDA_DIRECCION
 *
 * Idempotente: hace match por `codigo`, así que correrlo dos veces actualiza
 * en vez de duplicar.
 */
class TiendaSeeder extends Seeder
{
    public function run(): void
    {
        $codigo = Str::upper((string) env('TIENDA_CODIGO', 'PRINCIPAL'));
        $nombre = (string) env('TIENDA_NOMBRE', 'Sucursal Principal');

        $tienda = Tienda::updateOrCreate(
            ['codigo' => $codigo],
            [
                'nombre'    => $nombre,
                'slug'      => Str::slug($nombre),
                'rtn'       => env('TIENDA_RTN'),
                'telefono'  => env('TIENDA_TELEFONO'),
                'whatsapp'  => env('TIENDA_WHATSAPP'),
                'direccion' => env('TIENDA_DIRECCION'),
                'activa'    => true,
            ]
        );

        $this->configurarCorrelativos($tienda);

        $this->command?->info("✓ Tienda [{$tienda->codigo}] {$tienda->nombre}");
    }

    /**
     * Una tienda sin correlativos NO PUEDE VENDER.
     *
     * Se descubrió probando la pantalla de venta: la caja abría, el total se
     * calculaba, y al confirmar salía "la tienda no tiene configurado el
     * correlativo de Ticket interno". El mensaje era correcto — el hueco era
     * que instalar una tienda no la dejaba operativa.
     *
     * El prefijo sale del código de la sucursal, así que CENTRO numera
     * CENTRO-000001 y la sucursal del mall arranca su propia serie (§8.3 #10).
     */
    private function configurarCorrelativos(Tienda $tienda): void
    {
        $servicio = app(SiguienteCorrelativoService::class);

        foreach (TipoCorrelativo::cases() as $tipo) {
            $servicio->configurar($tienda, $tipo, prefijo: $tienda->codigo);
        }
    }
}
