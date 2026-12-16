<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
|--------------------------------------------------------------------------
| CUENTAS EN ESPERA (15-dic-2026)
|--------------------------------------------------------------------------
| "Que se pueda marcar como cuenta en espera y se le puedan ir agregando
| cosas, ya que a veces las va facturando así." Lo que está en pantalla se
| guarda a nombre de alguien («DOÑA MARÍA») y la caja queda libre para la
| siguiente. Después se retoma, se le agrega más y se cobra.
|
| Es de la TIENDA y no del turno (respuesta de Mauricio: "hasta cobrarla,
| aunque pasen días"): sigue ahí al cerrar caja y cualquier cajera la
| retoma. No es una venta: no consume número, no mueve inventario ni dinero.
| Como el carrito (§8.4), guarda las líneas tal como las maneja la pantalla.
|
| `carritos.cuenta_*`: la cuenta que se retomó y está en pantalla. Al poner
| en espera otra vez vuelve con su nombre; si se cierra el turno sin
| cobrarla, vuelve sola a la lista.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cuentas_en_espera', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tienda_id')->constrained('tiendas')->restrictOnDelete();
            $table->string('nombre', 80)->comment('A nombre de quién: «DOÑA MARÍA»');
            $table->jsonb('lineas')->comment('Las líneas como las maneja la pantalla de venta');
            $table->decimal('total', 14, 2)->default(0)->comment('Para mostrarlo en la lista; al cobrar se recalcula');
            $table->timestamp('desde')->comment('Cuándo se abrió la cuenta, aunque se haya retomado después');
            $table->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('actualizada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('tienda_id');
        });

        DB::statement('ALTER TABLE cuentas_en_espera ADD CONSTRAINT cuentas_en_espera_con_nombre CHECK (length(btrim(nombre)) > 0)');

        Schema::table('carritos', function (Blueprint $table): void {
            $table->string('cuenta_nombre', 80)->nullable()->comment('La cuenta en espera que se retomó y está en pantalla');
            $table->timestamp('cuenta_desde')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('carritos', function (Blueprint $table): void {
            $table->dropColumn(['cuenta_nombre', 'cuenta_desde']);
        });

        Schema::dropIfExists('cuentas_en_espera');
    }
};
