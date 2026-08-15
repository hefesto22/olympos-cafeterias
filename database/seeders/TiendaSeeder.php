<?php

declare(strict_types=1);

namespace Database\Seeders;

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
     * La lógica vive en SiguienteCorrelativoService::configurarTodos() y no
     * acá: la tienda también se crea desde el panel, y las dos puertas tienen
     * que dejarla en el mismo estado (§11).
     */
    private function configurarCorrelativos(Tienda $tienda): void
    {
        app(SiguienteCorrelativoService::class)->configurarTodos($tienda);
    }
}
