<?php

return [
    'default' => 'database',
    'connections' => [
        'database' => [
            'driver' => 'database',
            'table' => 'laravel_mail_jobs',
            'queue' => 'auth-mail',
            'retry_after' => 90,
            'after_commit' => false,
        ],
    ],
    'failed' => [
        'driver' => 'database-uuids',
        'database' => env('DB_CONNECTION', env('PLANE_RUNTIME') === 'pilot' ? 'pgsql' : 'sqlite'),
        'table' => 'laravel_mail_failed_jobs',
    ],
];
