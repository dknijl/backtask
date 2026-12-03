<?php

return [
    'default' => 'database',
    'stores' => [
        'database' => [
            'driver' => 'database',
            'table' => 'laravel_admin_cache',
            'lock_table' => 'laravel_admin_cache_locks',
        ],
    ],
];
