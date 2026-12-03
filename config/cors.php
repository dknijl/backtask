<?php

// Admin may run on a different port or subdomain from the API (including local development).
$configured = env('CORS_ALLOWED_ORIGINS', '');
$origins = array_filter(array_map('trim', explode(',', $configured)));
if (!$origins) {
    $origins = array_filter([env('ADMIN_BASE_URL'), env('WEB_URL'), env('APP_BASE_URL'), env('SPACE_BASE_URL'), env('APP_URL')]);
}
$allowed = [];
foreach ($origins as $url) {
    $parts = parse_url($url);
    if (isset($parts['scheme'], $parts['host']) && in_array($parts['scheme'], ['http', 'https'], true)
        && !str_contains($parts['host'], '*')) {
        $allowed[] = strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}

return [
    'paths' => ['api/*', 'auth/*'],
    'allowed_methods' => ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
    'allowed_headers' => ['Accept', 'Content-Type', 'X-CSRF-TOKEN', 'X-CSRFToken', 'X-Requested-With'],
    'allowed_origins' => array_values(array_unique($allowed)),
    'supports_credentials' => true,
];
