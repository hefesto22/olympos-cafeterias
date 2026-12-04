<?php

declare(strict_types=1);

use App\Domain\ValueObjects\RTN;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de proveedores (3-dic-2026, supermercado de Cololaca).
 *
 * ── Qué cambia ───────────────────────────────────────────────────────────
 * Hasta hoy el proveedor era un texto suelto en cada entrada ("solo entradas",
 * abarrotería, 13-oct-2026). El supermercado pidió "controlar proveedores y
 * compras": con texto suelto, "Distribuidora Occidente" y "distribuidora
 * occidente " son dos proveedores y el historial de compras no suma.
 *
 * ── Qué NO cambia ────────────────────────────────────────────────────────
 * `entradas.proveedor` se queda como SNAPSHOT del nombre al registrar (§8.4,
 * como la descripción en venta_lineas): si mañana se corrige el nombre en el
 * catálogo, la entrada de ayer sigue diciendo lo que decía el papel.
 *
 * ── Lo que ya existe ─────────────────────────────────────────────────────
 * Cada nombre distinto que ya se escribió en una entrada se vuelve un
 * proveedor del catálogo (sin distinguir mayúsculas, tildes ni espacios de
 * más), y sus entradas quedan ligadas a él. La lógica vive en
 * `vincularLoQueYaExiste()`, pública, para que el test la corra sobre datos
 * con la forma vieja.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proveedores', function (Blueprint $table): void {
            $table->id();

            $table->string('nombre', 150)
                ->comment('Como se le conoce en la tienda; es lo que se copia a cada entrada');
            $table->string('rtn', RTN::LONGITUD)->nullable();
            $table->string('telefono', 20)->nullable();
            $table->string('contacto', 150)->nullable()
                ->comment('Vendedor o agente que visita la tienda');
            $table->text('notas')->nullable();
            $table->boolean('activo')->default(true);

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Un nombre, un proveedor: sin distinguir mayúsculas ni espacios.
        DB::statement('CREATE UNIQUE INDEX proveedores_nombre_unico ON proveedores (lower(btrim(nombre)))');
        DB::statement('CREATE UNIQUE INDEX proveedores_rtn_unico ON proveedores (rtn) WHERE rtn IS NOT NULL');

        Schema::table('entradas', function (Blueprint $table): void {
            $table->foreignId('proveedor_id')->nullable()->after('fecha_operacion')
                ->constrained('proveedores')->restrictOnDelete();
            $table->index('proveedor_id');
        });

        $this->vincularLoQueYaExiste();
    }

    public function down(): void
    {
        Schema::table('entradas', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('proveedor_id');
        });

        Schema::dropIfExists('proveedores');
    }

    /**
     * Cada nombre distinto ya escrito en una entrada → un proveedor, y sus
     * entradas ligadas. Se puede correr dos veces sin duplicar nada.
     */
    public function vincularLoQueYaExiste(): void
    {
        $ahora = Carbon::now();

        $nombres = DB::table('entradas')
            ->whereNull('proveedor_id')
            ->whereNotNull('proveedor')
            ->whereRaw("btrim(proveedor) <> ''")
            ->orderBy('id')
            ->pluck('proveedor');

        foreach ($nombres as $nombre) {
            $limpio = preg_replace('/\s+/u', ' ', trim((string) $nombre)) ?? '';

            if ($limpio === '') {
                continue;
            }

            $id = DB::table('proveedores')
                ->whereRaw('lower(btrim(nombre)) = lower(?)', [$limpio])
                ->value('id');

            if ($id === null) {
                $id = DB::table('proveedores')->insertGetId([
                    'nombre'     => $limpio,
                    'activo'     => true,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }

            DB::table('entradas')
                ->whereNull('proveedor_id')
                ->whereRaw("lower(regexp_replace(btrim(proveedor), '\\s+', ' ', 'g')) = lower(?)", [$limpio])
                ->update(['proveedor_id' => $id]);
        }
    }
};
