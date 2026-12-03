<?php

$runtime = env('PLANE_RUNTIME', 'native');
if (!in_array($runtime, ['native', 'pilot'], true)) {
    throw new InvalidArgumentException('PLANE_RUNTIME must be native or pilot.');
}
$web = rtrim(env('WEB_URL') ?: (env('APP_BASE_URL') ?: env('APP_URL', 'http://127.0.0.1:8000')), '/');
$origin = env('ADMIN_BASE_URL') ?: $web;
$space = trim(env('SPACE_BASE_PATH', '/spaces/'), '/');
$path = trim(env('ADMIN_BASE_PATH', '/god-mode/'), '/');
$retention = static fn (string $key, int $default) => filter_var(env($key, $default), FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 0, 'default' => $default]]);

return [
    'worker_drain_seconds' => max(1, min(120, (int) env('PLANE_WORKER_DRAIN_SECONDS', 5))),
    'connections_per_ip' => max(1, min(1000, (int) env('PLANE_CONNECTIONS_PER_IP', 10))),
    'local_path' => env('PLANE_STORAGE_PATH', storage_path('framework/plane')),
    'version' => env('APP_VERSION', '1.5.1'),
    'adopt_database' => env('PLANE_ADOPT_DATABASE', false),
    'runtime' => $runtime,
    'web_url' => $web,
    'space_url' => rtrim(env('SPACE_BASE_URL') ?: $web, '/').'/'.($space === '' ? '' : $space.'/'),
    'admin_path' => $path,
    'space_path' => $space,
    'admin_url' => rtrim($origin, '/').'/'.($path === '' ? '' : $path.'/'),
    'member_session_age' => (int) env('SESSION_COOKIE_AGE', 604800),
    'member_cookie_secure' => App\Auth\CookieSecurity::secure(env('SESSION_SECURE_COOKIE'),
        $web, env('CORS_ALLOWED_ORIGINS')),
    'session_age' => (int) env('ADMIN_SESSION_COOKIE_AGE', 3600),
    'reset_timeout' => 3600, // Plane's PASSWORD_RESET_TIMEOUT, in seconds.
    'notification_driver' => env('PLANE_NOTIFICATION_DRIVER', $runtime === 'native' ? 'laravel' : 'legacy'),
    'digest_retention_days' => $retention('EMAIL_LOG_RETENTION_DAYS', 7),
    'api_log_retention_days' => $retention('API_ACTIVITY_LOG_RETENTION_DAYS', 14),
    'webhook_log_retention_days' => $retention('WEBHOOK_LOG_RETENTION_DAYS', 14),
    'bridge_token' => env('PLANE_AUTH_BRIDGE_TOKEN'),
    'trash_days' => $retention('HARD_DELETE_AFTER_DAYS', 60),
    'unuploaded_asset_days' => $retention('UNUPLOADED_ASSET_DELETE_DAYS', 7),
    'api_rate' => env('API_KEY_RATE_LIMIT', '60/minute'),
    'auth_rate' => env('AUTHENTICATION_RATE_LIMIT', '10/minute'),
];
