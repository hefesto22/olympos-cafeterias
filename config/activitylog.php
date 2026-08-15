<?php

declare(strict_types=1);

use Spatie\Activitylog\Actions\CleanActivityLogAction;
use Spatie\Activitylog\Actions\LogActivityAction;
use Spatie\Activitylog\Models\Activity;

return [

    /*
     * Si es false, no se guarda ninguna actividad en la base de datos.
     */
    'enabled' => env('ACTIVITYLOG_ENABLED', true),

    /*
     * Al ejecutar el comando de limpieza, se borran las actividades
     * más viejas que esta cantidad de días.
     */
    'clean_after_days' => 365,

    /*
     * Nombre de log por defecto cuando no se pasa uno al helper activity().
     */
    'default_log_name' => 'default',

    /*
     * Driver de auth para resolver el usuario que causa la actividad.
     * Con null se usa el driver actual de Laravel.
     */
    'default_auth_driver' => null,

    /*
     * Si es true, la relación subject incluye modelos borrados en suave.
     */
    'include_soft_deleted_subjects' => false,

    /*
     * Modelo usado para registrar actividad. Debe implementar
     * Spatie\Activitylog\Contracts\Activity y extender Model.
     */
    'activity_model' => Activity::class,

    /*
     * Atributos excluidos del log en TODOS los modelos.
     * Se combinan con los logExcept() de cada modelo.
     *
     * ⚠️ §13: nunca dejar que una credencial o un token llegue al log.
     */
    'default_except_attributes' => [
        'password',
        'remember_token',
    ],

    /*
     * Con buffer activo las actividades se acumulan en memoria y se
     * insertan en un solo INSERT después de enviar la respuesta.
     * Solo vale la pena con alto volumen por request.
     */
    'buffer' => [
        'enabled' => env('ACTIVITYLOG_BUFFER_ENABLED', false),
    ],

    /*
     * Clases de acción intercambiables para registrar y limpiar.
     * Una clase propia debe extender la original.
     */
    'actions' => [
        'log_activity' => LogActivityAction::class,
        'clean_log'    => CleanActivityLogAction::class,
    ],
];
