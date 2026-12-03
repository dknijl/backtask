<?php

namespace App\Auth;

final class ReturnPath
{
    /** Only return a path that remains local after a browser or router decodes it. */
    public static function local(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 500) {
            return '';
        }
        $path = $value;
        for ($i = 0; $i <= 3; $i++) {
            if (!str_starts_with($path, '/') || str_starts_with($path, '//') || str_contains($path, '..')
                || str_contains($path, '\\') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
                return '';
            }
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                return $value;
            }
            $path = $decoded;
        }
        return '';
    }

    public static function spaceDestination(mixed $value): string
    {
        $base = rtrim(config('plane.space_url'), '/');
        $path = self::local($value);
        $pathname = substr($path, 0, strcspn($path, '?#'));
        // The board sends its browser pathname. Older Space clients send a path relative to the mount.
        $mounts = [parse_url($base, PHP_URL_PATH), '/'.config('plane.space_path')];
        foreach ($mounts as $prefix) {
            $mount = rtrim((string) $prefix, '/');
            if ($mount !== '' && ($pathname === $mount || str_starts_with($pathname, $mount.'/'))) {
                $path = substr($path, strlen($mount));
                break;
            }
        }
        return $base.'/'.ltrim($path, '/');
    }
}
