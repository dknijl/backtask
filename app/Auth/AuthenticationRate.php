<?php

namespace App\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;

final class AuthenticationRate
{
    public static function exceeded(Request $request, string $scope): bool
    {
        if (!preg_match('~^([1-9][0-9]*)/(s(?:ec(?:ond)?)?|m(?:in(?:ute)?)?|h(?:our)?|d(?:ay)?)$~i',
            config('plane.auth_rate'), $matches)) {
            throw new LogicException('Invalid AUTHENTICATION_RATE_LIMIT');
        }
        $seconds = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][strtolower($matches[2][0])];

        return RateLimiter::hit($scope.':'.$request->ip(), $seconds) > (int) $matches[1];
    }
}
