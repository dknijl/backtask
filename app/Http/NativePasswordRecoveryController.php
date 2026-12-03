<?php

namespace App\Http;

use App\Auth\AuthenticationRate;
use App\Auth\PasswordStrength;
use App\Auth\PlaneUser;
use App\Instance\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NativePasswordRecoveryController
{
    public function forgot(Request $request, PasswordRecoveryController $recovery): JsonResponse
    {
        if (AuthenticationRate::exceeded($request, 'member-auth')) {
            return response()->json(['error_code' => 5900, 'error_message' => 'RATE_LIMIT_EXCEEDED'], 429);
        }
        if (!DB::table('instances')->whereNull('deleted_at')->latest('created_at')->value('is_setup_done')) {
            return response()->json(['error_code' => 5000, 'error_message' => 'INSTANCE_NOT_CONFIGURED'], 400);
        }
        if (!Settings::read(['EMAIL_HOST' => config('instance.flags.EMAIL_HOST')])['EMAIL_HOST']) {
            return response()->json(['error_code' => 5025, 'error_message' => 'SMTP_NOT_CONFIGURED'], 400);
        }
        $email = $request->input('email');
        if (!is_string($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['error_code' => 5005, 'error_message' => 'INVALID_EMAIL'], 400);
        }
        $user = PlaneUser::where('email', mb_strtolower(trim($email)))->first();
        if (!$user) {
            return response()->json(['error_code' => 5060, 'error_message' => 'USER_DOES_NOT_EXIST'], 400);
        }
        $site = config($request->is('auth/spaces/*') ? 'plane.space_url' : 'plane.web_url');
        $recovery->issueFor($user->id, $user->email, $site);
        return response()->json(['message' => 'Check your email to reset your password']);
    }

    public function reset(Request $request, string $uidb64, string $token, PasswordRecoveryController $recovery): RedirectResponse
    {
        $space = $request->is('auth/spaces/*');
        $site = rtrim(config($space ? 'plane.space_url' : 'plane.web_url'), '/');
        $error = static fn (int $code, string $message): RedirectResponse => redirect()->away($site.'/accounts/reset-password/?'.http_build_query([
            'error_code' => $code, 'error_message' => $message,
        ]));
        if (AuthenticationRate::exceeded($request, 'member-auth')) {
            return $error(5900, 'RATE_LIMIT_EXCEEDED');
        }
        $id = base64_decode(strtr($uidb64, '-_', '+/'), true);
        $user = is_string($id) && Str::isUuid($id) ? PlaneUser::find($id) : null;
        if (!$recovery->validToken($user, $token)) {
            return $error(5125, 'INVALID_PASSWORD_TOKEN');
        }
        $password = $request->input('password');
        if (!is_string($password) || $password === '') {
            return $error(5020, 'INVALID_PASSWORD');
        }
        if (!PasswordStrength::accepts($password)) {
            return $error(5021, 'PASSWORD_TOO_WEAK');
        }
        if (!$recovery->consumeFor($id, $token, $password)->isSuccessful()) {
            return $error(5125, 'INVALID_PASSWORD_TOKEN');
        }
        return redirect()->away($space ? $site.'/' : $site.'/sign-in?success=True');
    }
}
