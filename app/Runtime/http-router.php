<?php

// Only the managed gateway supplies the capability, original peer, and public authority.
$capability = getenv('PLANE_LISTENER_CAPABILITY');
if ($capability && isset($_SERVER['HTTP_X_PLANE_PROBE'])) {
    echo hash_hmac('sha256', $_SERVER['HTTP_X_PLANE_PROBE'], $capability);
    return;
}
if (!$capability || !hash_equals($capability, $_SERVER['HTTP_X_PLANE_LISTENER'] ?? '')) {
    http_response_code(403);
    return;
}
// PHP's cli-server SAPI exposes inherited environment via getenv(), while Laravel reads its
// storage directory from the server/env superglobals. Keep HTTP on the launcher's installation.
$storage = getenv('LARAVEL_STORAGE_PATH');
if (is_string($storage) && $storage !== '') {
    $_ENV['LARAVEL_STORAGE_PATH'] = $storage;
}
$_SERVER['REMOTE_ADDR'] = $_SERVER['HTTP_X_PLANE_PEER'];
$_SERVER['SERVER_PORT'] = getenv('PLANE_LISTENER_PORT');
unset($_SERVER['HTTP_X_PLANE_LISTENER'], $_SERVER['HTTP_X_PLANE_PEER']);

$path = rawurldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '/');
if (!str_contains($path, "\0") && !str_contains($path, '\\')) {
    $public = realpath($_SERVER['DOCUMENT_ROOT']);
    $file = realpath($public.'/'.$path);
    if ($file !== false && str_starts_with($file, $public.'/') && is_file($file)
        && strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
        return false;
    }
}
require dirname(__DIR__, 2).'/public/index.php';
