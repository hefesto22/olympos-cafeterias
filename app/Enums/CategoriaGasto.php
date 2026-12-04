<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * En qué se fue la plata que no es mercadería (13-oct-2026).
 *
 * Son las categorías de cualquier negocio chico —no de un rubro—, y alcanzan
 * para la pregunta que la dueña hace a fin de mes: "¿en qué se me fue?". Un
 * gasto raro va a «Otros» con su concepto escrito.
 *
 * La mercadería NO es un gasto: entra por Entradas, va al inventario y se
 * vuelve costo cuando se vende. Registrarla acá la contaría dos veces.
 */
enum CategoriaGasto: string
{
    case Servicios = 'servicios';
    case Alquiler = 'alquiler';
    case Sueldos = 'sueldos';
    case Transporte = 'transporte';
    case Mantenimiento = 'mantenimiento';
    case Impuestos = 'impuestos';
    case Insumos = 'insumos';
    case Publicidad = 'publicidad';
    case Otros = 'otros';

    public function etiqueta(): string
    {
        return match ($this) {
            self::Servicios     => 'Luz, agua, teléfono e internet',
            self::Alquiler      => 'Alquiler del local',
            self::Sueldos       => 'Sueldos y pagos a personal',
            self::Transporte    => 'Transporte y fletes',
            self::Mantenimiento => 'Mantenimiento y reparaciones',
            self::Impuestos     => 'Impuestos, permisos y trámites',
            self::Insumos       => 'Insumos del local (bolsas, limpieza)',
            self::Publicidad    => 'Publicidad',
            self::Otros         => 'Otros',
        };
    }

    /** @return array<int, string> */
    public static function valores(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return array<string, string> */
    public static function opciones(): array
    {
        $opciones = [];

        foreach (self::cases() as $caso) {
            $opciones[$caso->value] = $caso->etiqueta();
        }

        return $opciones;
    }
}
