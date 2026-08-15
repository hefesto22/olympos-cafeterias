<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            AdminUserSeeder::class,
            BrandingSettingSeeder::class,
            TiendaSeeder::class,
        ]);

        /*
         * Los PERFILES DE RUBRO no se llaman desde aquí a propósito (§1.1).
         * Instalar una cafetería es:
         *     php artisan db:seed --class=PerfilCafeteriaSeeder
         * y una perfumería será --class=PerfilPerfumeriaSeeder.
         *
         * Son COMPONIBLES: se puede sembrar uno, varios o todos sin pisarse,
         * porque cada uno hace match por slug. Meterlos aquí obligaría a que
         * toda instalación cargue el menú de una cafetería.
         */
    }
}
