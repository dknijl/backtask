<?php

namespace App\Workspaces;

final class ExternalMember
{
    public static function user(object $user, bool $email = true): array
    {
        $data = ['id' => $user->member_id ?? $user->id, 'first_name' => $user->first_name, 'last_name' => $user->last_name,
            'display_name' => $user->display_name, 'avatar' => $user->avatar,
            'avatar_url' => $user->avatar_asset_id ? '/api/assets/v2/static/'.$user->avatar_asset_id.'/' : ($user->avatar ?: null)];
        if ($email) {
            $data['email'] = $user->email;
        }
        return $data;
    }
}
