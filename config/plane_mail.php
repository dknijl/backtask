<?php

return [
    'use_instance_settings' => (string) env('SKIP_ENV_VAR', '1') === '1',
    'django_key' => env('SECRET_KEY'),
    'defaults' => [
        'EMAIL_HOST' => env('EMAIL_HOST', ''),
        'EMAIL_PORT' => env('EMAIL_PORT', 587),
        'EMAIL_HOST_USER' => env('EMAIL_HOST_USER', ''),
        'EMAIL_HOST_PASSWORD' => env('EMAIL_HOST_PASSWORD', ''),
        'EMAIL_USE_TLS' => env('EMAIL_USE_TLS', '1'),
        'EMAIL_USE_SSL' => env('EMAIL_USE_SSL', '0'),
        'EMAIL_FROM' => env('EMAIL_FROM', 'Team Backtask <team@mailer.plane.so>'),
    ],
];
