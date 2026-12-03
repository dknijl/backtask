<?php

namespace App\Auth;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

final class MemberLogin
{
    /** The caller verifies credentials and eligibility under the account lock. */
    public static function issue(PlaneUser $user, string $medium, Request $request, MemberSession $session): Cookie
    {
        if (!$user->is_active) {
            DB::table('laravel_account_notices')->insert(['id' => (string) Str::uuid(), 'kind' => 'activated',
                'recipient' => $user->email, 'site' => config('plane.web_url')]);
        }
        $now = now();
        $user->forceFill(['is_active' => true, 'last_active' => $now, 'last_login' => $now,
            'last_login_time' => $now, 'last_login_ip' => $request->ip(), 'last_login_uagent' => $request->userAgent() ?? '',
            'last_login_medium' => $medium, 'token_updated_at' => $now, 'token' => bin2hex(random_bytes(32))])->save();
        return $session->cookie($session->issue($user)['expires_at']);
    }
}
