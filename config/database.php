<?php

return [
    'default' => env('DB_CONNECTION', env('PLANE_RUNTIME') === 'pilot' ? 'pgsql' : 'sqlite'),
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_DATABASE', rtrim(env('PLANE_STORAGE_PATH', storage_path('framework/plane')), '/').'/database.sqlite'),
            'prefix' => '',
            'foreign_key_constraints' => true,
            'transaction_mode' => 'IMMEDIATE',
            'journal_mode' => 'WAL',
            'synchronous' => 'FULL',
            'busy_timeout' => 5000,
        ],
        'pgsql' => [
            'driver' => 'pgsql',
            'url' => env('DB_URL'),
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '5432'),
            'database' => env('DB_DATABASE', 'plane'),
            'username' => env('DB_USERNAME', 'plane'),
            'password' => env('DB_PASSWORD', ''),
            // Laravel binds UTC datetimes without offsets. Match Django on non-UTC database hosts.
            'timezone' => 'UTC',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => env('DB_SSLMODE', 'prefer'),
            'mask_bindings_in_exception_messages' => true,
        ],
    ],
    'migrations' => ['table' => 'laravel_admin_migrations', 'update_date_on_publish' => true],
];
