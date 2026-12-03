<?php

namespace App\Auth;

use Carbon\CarbonImmutable;

final class BrowserIdentity
{
    public static function serialize(PlaneUser $user, bool $admin = false): array
    {
        $data = $user->only(['id', 'avatar', 'cover_image', 'display_name', 'email', 'first_name', 'last_name',
            'is_active', 'is_bot', 'user_timezone', 'username', 'is_password_autoset']);
        $data['is_email_verified'] = (bool) $user->is_email_verified;
        $data['avatar_url'] = $user->avatar_asset_id ? '/api/assets/v2/static/'.$user->avatar_asset_id.'/' : ($user->avatar ?: null);
        $data['date_joined'] = self::timestamp($user->date_joined);
        if (!$admin) {
            $data['cover_image_url'] = $user->cover_image_asset_id ? '/api/assets/v2/static/'.$user->cover_image_asset_id.'/' : ($user->cover_image ?: null);
            $data['last_login_time'] = self::timestamp($user->last_login_time);
            $data['last_login_medium'] = $user->last_login_medium;
        }
        return $data;
    }

    private static function timestamp(?string $value): ?string
    {
        return $value === null ? null : CarbonImmutable::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s.u\Z');
    }
}
