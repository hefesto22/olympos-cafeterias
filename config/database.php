<?php

declare(strict_types=1);

use Illuminate\Support\Str;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Database Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the database connections below you wish
    | to use as your default connection for database operations. This is
    | the connection which will be utilized unless another connection
    | is explicitly specified when you execute a query / statement.
    |
    */

    'default' => env('DB_CONNECTION', 'pgsql'),

    /*
    |--------------------------------------------------------------------------
    | Database Connections
    |--------------------------------------------------------------------------
    |
    | Below are all of the database connections defined for your application.
    | An example configuration is provided for each database system which
    | is supported by Laravel. You're free to add / remove connections.
    |
    */

    'connections' => [

        /*
        |----------------------------------------------------------------------
        | REGLA DE PARIDAD (§7.1) — PostgreSQL y nada más
        |----------------------------------------------------------------------
        |
        | Este producto corre sobre PostgreSQL 18 en desarrollo, pruebas, CI y
        | producción. Las conexiones sqlite, mysql, mariadb y sqlsrv que trae
        | Laravel por defecto se eliminaron a propósito el 15-ago-2026:
        |
        |  - Nunca se usan: el dominio depende de CHECK constraints, índices
        |    parciales, COALESCE en únicos, JSONB, CTEs recursivos, FOR UPDATE
        |    y NUMERIC exacto. Un test que pasa en SQLite y falla en Postgres
        |    da confianza falsa sobre dinero e inventario.
        |  - Dejarlas definidas invita a que alguien cambie DB_CONNECTION "solo
        |    para probar". Al no existir, la regla la hace cumplir la config.
        |
        | Si algún día hace falta otro motor, se agrega con su propio ADR.
        |
        */

        'pgsql' => [
            'driver'           => 'pgsql',
            'url'              => env('DB_URL'),
            'host'             => env('DB_HOST', '127.0.0.1'),
            'port'             => env('DB_PORT', '5432'),
            'database'         => env('DB_DATABASE', 'pos_dev'),
            'username'         => env('DB_USERNAME', 'postgres'),
            'password'         => env('DB_PASSWORD', ''),
            'charset'          => env('DB_CHARSET', 'utf8'),
            'prefix'           => '',
            'prefix_indexes'   => true,
            'search_path'      => env('DB_SCHEMA', 'public'),
            'sslmode'          => env('DB_SSLMODE', 'prefer'),
            'application_name' => env('APP_NAME', 'Laravel'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Migration Repository Table
    |--------------------------------------------------------------------------
    |
    | This table keeps track of all the migrations that have already run for
    | your application. Using this information, we can determine which of
    | the migrations on disk haven't actually been run on the database.
    |
    */

    'migrations' => [
        'table'                  => 'migrations',
        'update_date_on_publish' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Redis Databases
    |--------------------------------------------------------------------------
    |
    | Redis is an open source, fast, and advanced key-value store that also
    | provides a richer body of commands than a typical key-value system
    | such as Memcached. You may define your connection settings here.
    |
    */

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster'    => env('REDIS_CLUSTER', 'redis'),
            'prefix'     => env('REDIS_PREFIX', Str::slug((string) env('APP_NAME', 'laravel')).'-database-'),
            'persistent' => env('REDIS_PERSISTENT', false),
        ],

        'default' => [
            'url'               => env('REDIS_URL'),
            'host'              => env('REDIS_HOST', '127.0.0.1'),
            'username'          => env('REDIS_USERNAME'),
            'password'          => env('REDIS_PASSWORD'),
            'port'              => env('REDIS_PORT', '6379'),
            'database'          => env('REDIS_DB', '0'),
            'max_retries'       => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base'      => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap'       => env('REDIS_BACKOFF_CAP', 1000),
        ],

        'cache' => [
            'url'               => env('REDIS_URL'),
            'host'              => env('REDIS_HOST', '127.0.0.1'),
            'username'          => env('REDIS_USERNAME'),
            'password'          => env('REDIS_PASSWORD'),
            'port'              => env('REDIS_PORT', '6379'),
            'database'          => env('REDIS_CACHE_DB', '1'),
            'max_retries'       => env('REDIS_MAX_RETRIES', 3),
            'backoff_algorithm' => env('REDIS_BACKOFF_ALGORITHM', 'decorrelated_jitter'),
            'backoff_base'      => env('REDIS_BACKOFF_BASE', 100),
            'backoff_cap'       => env('REDIS_BACKOFF_CAP', 1000),
        ],

    ],

];
