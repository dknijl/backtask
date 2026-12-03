<?php

namespace App\Instance;

use Fernet\Fernet;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class Settings
{
    public static function read(array $defaults): array
    {
        if (!config('plane_mail.use_instance_settings')) {
            return $defaults;
        }
        $rows = DB::table('instance_configurations')->whereNull('deleted_at')->whereIn('key', array_keys($defaults))
            ->get(['key', 'value', 'is_encrypted']);
        foreach ($rows as $row) {
            $defaults[$row->key] = $row->is_encrypted && $row->value !== '' && $row->value !== null
                ? self::decrypt($row->value) : $row->value;
        }
        return $defaults;
    }

    public static function encrypt(#[\SensitiveParameter] string $value): string
    {
        return self::cipher()->encode($value);
    }

    public static function decrypt(#[\SensitiveParameter] string $value): string
    {
        $plain = self::cipher()->decode($value);
        if (!is_string($plain)) {
            throw new RuntimeException('Could not decrypt an instance setting.');
        }
        return $plain;
    }

    private static function cipher(): Fernet
    {
        $secret = config('plane_mail.django_key') ?: config('app.key');
        if (!is_string($secret) || $secret === '') {
            throw new RuntimeException('SECRET_KEY is required to read encrypted instance settings.');
        }
        $bytes = hash_pbkdf2('sha256', $secret, 'salt', 100000, 32, true);
        return new Fernet(strtr(base64_encode($bytes), '+/', '-_'));
    }
}
