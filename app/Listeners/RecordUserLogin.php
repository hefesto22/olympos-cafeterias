<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Models\User;
use App\Support\EspejoDeConsulta;
use Illuminate\Auth\Events\Login;

class RecordUserLogin
{
    /**
     * Handle the event.
     */
    public function handle(Login $event): void
    {
        /*
         * En la copia de consulta no se escribe nada (4-dic-2026). Va acá y no
         * en el registro del evento: Laravel descubre este listener solo, por
         * el tipo del parámetro, aunque no se registre a mano.
         */
        if (EspejoDeConsulta::activo()) {
            return;
        }

        /** @var User $user */
        $user = $event->user;
        $user->recordLogin(
            request()->ip()
        );
    }
}
