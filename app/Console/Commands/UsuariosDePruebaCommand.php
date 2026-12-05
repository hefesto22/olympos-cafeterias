<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Rol;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

/**
 * Usuarios para PROBAR una instalación antes de abrir la tienda (5-dic-2026):
 * un administrador y dos cajeros, todos con la misma clave.
 *
 *     php artisan pos:usuarios-prueba                   ← clave nueva al azar
 *     php artisan pos:usuarios-prueba --clave=xxxxxxxx  ← la que se le pase
 *     php artisan pos:usuarios-prueba --desactivar      ← antes de abrir
 *
 * Dos cajeros y no uno: lo que más se prueba es que uno no vea el turno, las
 * ventas ni el corte del otro.
 *
 * Correrlo otra vez no duplica nada: reactiva los tres y les pone la clave
 * nueva. Desactivar NO los borra: si vendieron en las pruebas, sus ventas y
 * sus turnos apuntan a ellos.
 *
 * NO es interactivo, igual que pos:instalar: lo llaman los scripts de Windows.
 */
final class UsuariosDePruebaCommand extends Command
{
    /**
     * Correo => [nombre, rol]. Dominio `.test`: reservado, nunca es de nadie.
     *
     * @var array<string, array{0: string, 1: Rol}>
     */
    private const USUARIOS = [
        'administrador@prueba.test' => ['Administrador (prueba)', Rol::Administrador],
        'cajero1@prueba.test'       => ['Cajero 1 (prueba)', Rol::Cajera],
        'cajero2@prueba.test'       => ['Cajero 2 (prueba)', Rol::Cajera],
    ];

    private const LARGO_MINIMO = 8;

    /** @var string */
    protected $signature = 'pos:usuarios-prueba
        {--clave= : Clave para los tres (mínimo 8). Sin esto se genera una}
        {--desactivar : Los deja sin acceso. Correrlo antes de abrir la tienda}';

    /** @var string */
    protected $description = 'Crea un administrador y dos cajeros de prueba, o los desactiva';

    public function handle(): int
    {
        if ($this->option('desactivar') === true) {
            return $this->desactivar();
        }

        foreach ([Rol::Administrador, Rol::Cajera] as $rol) {
            if (Role::query()->where('name', $rol->value)->doesntExist()) {
                $this->error("No existe el rol {$rol->etiqueta()}. Corré primero: php artisan db:seed --class=RolesDeCafeteriaSeeder");

                return self::FAILURE;
            }
        }

        $opcion = $this->option('clave');
        $clave = is_string($opcion) && $opcion !== '' ? $opcion : self::claveNueva();

        if (mb_strlen($clave) < self::LARGO_MINIMO) {
            $this->error('La clave tiene que tener al menos '.self::LARGO_MINIMO.' caracteres.');

            return self::FAILURE;
        }

        $filas = [];

        foreach (self::USUARIOS as $correo => [$nombre, $rol]) {
            $usuario = User::query()->firstOrNew(['email' => $correo]);
            $usuario->fill(['name' => $nombre, 'password' => $clave, 'is_active' => true])->save();

            /*
             * Desde la consola Shield NO pone panel_user (solo lo hace en una
             * petición web), y sin él no se entra al panel.
             */
            $usuario->syncRoles(array_filter([
                $rol->value,
                Utils::isPanelUserRoleEnabled() ? Utils::getPanelUserRoleName() : null,
            ]));

            $filas[] = [$correo, $rol->etiqueta(), $clave];
        }

        $this->info('✓ Usuarios de prueba listos.');
        $this->table(['Correo', 'Rol', 'Clave'], $filas);
        $this->warn('Antes de abrir la tienda: php artisan pos:usuarios-prueba --desactivar');

        return self::SUCCESS;
    }

    private function desactivar(): int
    {
        $cuantos = User::query()
            ->whereIn('email', array_keys(self::USUARIOS))
            ->update(['is_active' => false]);

        $this->info($cuantos === 0
            ? 'No había usuarios de prueba.'
            : "✓ {$cuantos} usuarios de prueba desactivados: ya no pueden entrar.");

        return self::SUCCESS;
    }

    /**
     * Fácil de escribir en el teclado de la caja y distinta en cada
     * instalación: «prueba-» y seis dígitos.
     */
    private static function claveNueva(): string
    {
        return 'prueba-'.str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
    }
}
