<?php

namespace App\Auth;

use App\Instance\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class VerifiedOAuthAccount
{
    /** Bind the verified issuer and subject to exactly one account. The caller owns the transaction. */
    public static function link(OAuthProvider $provider, array $identity, #[\SensitiveParameter] array $tokens): PlaneUser
    {
        $email = mb_strtolower(trim($identity['email']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new OAuthFailure('INVALID_EMAIL');
        }
        $user = PlaneUser::where('email', $email)->lockForUpdate()->first();
        $links = DB::table('accounts')->where('provider', $provider->name)->where('provider_account_id', $identity['subject']);
        $link = (clone $links)->lockForUpdate()->first();
        $metadata = $link ? json_decode($link->metadata, true, flags: JSON_THROW_ON_ERROR) : [];
        if ($link && (!$user || $link->user_id !== $user->id || ($metadata['plane_oauth_issuer'] ?? $identity['issuer']) !== $identity['issuer'])) {
            throw $provider->failure();
        }
        if (!$user) {
            $flags = Settings::read(['ENABLE_SIGNUP' => config('instance_defaults.ENABLE_SIGNUP.value', '1')]);
            if ((string) $flags['ENABLE_SIGNUP'] === '0' && !\App\Workspaces\InvitationLifetime::active(DB::table('workspace_member_invites'))->whereNull('deleted_at')->whereNull('responded_at')->where('email', $email)->exists()) {
                throw new OAuthFailure('SIGNUP_DISABLED');
            }
            // An OAuth-only account has a Django-readable unusable password until the owner sets one.
            $user = CreateAccount::withPassword($email, '!'.bin2hex(random_bytes(20)), $identity['first_name'], $identity['last_name'], '');
            $user->is_password_autoset = true;
            $user->avatar = self::avatar($identity['avatar']);
        } else {
            if ($user->is_bot || (!$user->is_active && $user->last_logout_time !== null)) {
                throw new OAuthFailure($user->is_bot ? 'BOT_USER_LOGIN_FORBIDDEN' : 'USER_ACCOUNT_DEACTIVATED');
            }
            $key = 'ENABLE_'.strtoupper($provider->name).'_SYNC';
            if ((string) Settings::read([$key => config('instance_defaults.'.$key.'.value', '0')])[$key] === '1') {
                $user->first_name = $identity['first_name'];
                $user->last_name = $identity['last_name'];
                $user->display_name = explode('@', $email)[0];
                $user->avatar = self::avatar($identity['avatar']);
                $user->avatar_asset_id = null;
            }
        }
        $user->is_email_verified = true;
        $user->save();
        $values = $tokens + ['last_connected_at' => now(), 'updated_at' => now(), 'metadata' => json_encode(['plane_oauth_issuer' => $identity['issuer']] + $metadata)];
        if ($link) {
            $links->update($values);
        } else {
            DB::table('accounts')->insert($values + ['id' => (string) Str::uuid(), 'user_id' => $user->id, 'provider' => $provider->name,
                'provider_account_id' => $identity['subject'], 'created_at' => now()]);
        }
        return $user;
    }

    private static function avatar(string $url): string
    {
        return filter_var($url, FILTER_VALIDATE_URL) && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) ? $url : '';
    }
}
