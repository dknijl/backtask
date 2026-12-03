<?php

return [
    'driver' => 'database',
    'table' => 'laravel_admin_sessions',
    'cookie' => 'plane_admin_session',
    'path' => '/api/instances',
    'domain' => env('COOKIE_DOMAIN') ?: null,
    'lifetime' => max(1, (int) ceil((int) env('ADMIN_SESSION_COOKIE_AGE', 3600) / 60)),
    'http_only' => true,
    'same_site' => 'lax',
    'secure' => App\Auth\CookieSecurity::secure(env('SESSION_SECURE_COOKIE'),
        env('ADMIN_BASE_URL') ?: (env('WEB_URL') ?: (env('APP_BASE_URL') ?: env('APP_URL'))), env('CORS_ALLOWED_ORIGINS')),
    'encrypt' => false,
    'serialization' => 'json',
];
