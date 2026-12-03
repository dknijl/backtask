<?php

namespace App\Auth;

use InvalidArgumentException;

final class CookieSecurity
{
    public static function secure(mixed $override, ?string $origin, ?string $cors): bool
    {
        if ($override !== null && $override !== '' && $override !== 'auto') {
            return filter_var($override, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                ?? throw new InvalidArgumentException('SESSION_SECURE_COOKIE must be true, false or auto.');
        }
        if (strtolower((string) parse_url($origin ?? '', PHP_URL_SCHEME)) === 'https') {
            return true;
        }
        $origins = array_filter(array_map('trim', explode(',', $cors ?? '')));
        foreach ($origins as $allowed) {
            if (strtolower((string) parse_url($allowed, PHP_URL_SCHEME)) !== 'https') {
                return false;
            }
        }
        return $origins !== [] || !$origin;
    }
}
