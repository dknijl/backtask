<?php

namespace App\Auth;

final class DjangoPassword
{
    /** Return an aggregate-safe label; never print credential material, even for malformed rows. */
    public static function inventory(string $encoded): array
    {
        if ($encoded === '' || str_starts_with($encoded, '!')) {
            return ['No usable password', true];
        }
        [$scheme, $rest] = array_pad(explode('$', $encoded, 2), 2, '');
        if (in_array($scheme, ['pbkdf2_sha256', 'pbkdf2_sha1'], true)) {
            $parts = explode('$', $rest);
            $length = $scheme === 'pbkdf2_sha256' ? 32 : 20;
            if (count($parts) === 3 && ctype_digit($parts[0]) && (int) $parts[0] > 0 && $parts[1] !== ''
                && strlen((string) base64_decode($parts[2], true)) === $length) {
                return [$scheme, true];
            }
        }
        if ($scheme === 'bcrypt_sha256' && preg_match('~^\$2[aby]\$[0-9]{2}\$[./a-zA-Z0-9]{53}$~D', $rest)) {
            return [$scheme, true];
        }
        if ($scheme === 'argon2') {
            $info = password_get_info('$'.$rest);
            if (in_array($info['algoName'], ['argon2id', 'argon2i'], true) && in_array($info['algoName'], password_algos(), true)) {
                return [$scheme, true];
            }
            return ['Unsupported or malformed Argon2', false];
        }
        return [$scheme === 'scrypt' ? 'Unsupported scrypt' : 'Unsupported or malformed', false];
    }

    public static function encode(#[\SensitiveParameter] string $password): string
    {
        // Match the current project pin, Django 5.2's default PBKDF2PasswordHasher.
        $iterations = 1_000_000;
        $salt = bin2hex(random_bytes(16));
        $digest = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        return implode('$', ['pbkdf2_sha256', $iterations, $salt, base64_encode($digest)]);
    }

    public static function matches(#[\SensitiveParameter] string $password, string $encoded): bool
    {
        [$scheme, $rest] = array_pad(explode('$', $encoded, 2), 2, '');
        if ($scheme === 'argon2' && str_starts_with($rest, 'argon2')) {
            return password_verify($password, '$'.$rest);
        }
        if ($scheme === 'bcrypt_sha256') {
            return password_verify(hash('sha256', $password), $rest);
        }
        if (!in_array($scheme, ['pbkdf2_sha256', 'pbkdf2_sha1'], true)) {
            return false;
        }
        $parts = explode('$', $rest);
        if (count($parts) !== 3 || !ctype_digit($parts[0]) || (int) $parts[0] < 1 || $parts[1] === '') {
            return false;
        }
        [$iterations, $salt, $expected] = $parts;
        $algorithm = $scheme === 'pbkdf2_sha256' ? 'sha256' : 'sha1';
        $derived = hash_pbkdf2($algorithm, $password, $salt, (int) $iterations, 0, true);

        return hash_equals($expected, base64_encode($derived));
    }
}
