<?php

namespace App\Auth;

use ZxcvbnPhp\Zxcvbn;

final class PasswordStrength
{
    public static function accepts(#[\SensitiveParameter] string $password): bool
    {
        $estimator = new Zxcvbn();
        foreach (array_unique([mb_substr($password, 0, 128), mb_substr($password, -128)]) as $window) {
            if ($estimator->passwordStrength($window)['score'] >= 3) {
                return true;
            }
        }
        return false;
    }
}
