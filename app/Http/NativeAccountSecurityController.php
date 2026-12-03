<?php

namespace App\Http;

use App\Auth\AuthenticationRate;
use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\Auth\PasswordStrength;
use App\Auth\PlaneUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

final class NativeAccountSecurityController
{
    public function password(Request $request, MemberSession $session, CredentialController $credential): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        if (AuthenticationRate::exceeded($request, 'member-auth')) {
            return $this->error(5900, 'RATE_LIMIT_EXCEEDED', 429);
        }
        $initial = $request->is('auth/set-password');
        $password = $request->input($initial ? 'password' : 'new_password');
        $old = $request->input('old_password');
        if ($initial && !$user->is_password_autoset) {
            return $this->error(5145, 'PASSWORD_ALREADY_SET');
        }
        if (!$initial && ((!$user->is_password_autoset && (!is_string($old) || $old === '')) || !is_string($password) || $password === '')) {
            return $this->error(5138, 'MISSING_PASSWORD');
        }
        if (!is_string($password) || !PasswordStrength::accepts($password)) {
            return $initial ? $this->error(5020, 'INVALID_PASSWORD') : $this->error(5021, 'PASSWORD_TOO_WEAK');
        }
        $changed = $credential->changeFor($session, $password, $old, $initial);
        if (!$changed->isSuccessful()) {
            if ($changed->status() === 401) {
                return $changed;
            }
            $reason = $changed->getData(true)['error_message'];
            return $this->error($reason === 'PASSWORD_ALREADY_SET' ? 5145 : 5135, $reason);
        }
        $data = $initial ? BrowserIdentity::serialize($user->fresh()) : ['message' => 'Password updated successfully'];
        return response()->json($data)->withCookie($changed->headers->getCookies()[0]);
    }

    public function email(Request $request, MemberSession $session, EmailChangeController $changes): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        if (AuthenticationRate::exceeded($request, 'member-auth')) {
            return $this->error(5900, 'RATE_LIMIT_EXCEEDED', 429);
        }
        $email = $request->input('email');
        $email = is_string($email) ? mb_strtolower(trim($email)) : '';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['error' => $email === '' ? 'Email is required' : 'Invalid email format'], 400);
        }
        if ($user->email === $email || PlaneUser::where('email', $email)->exists()) {
            return response()->json(['error' => $user->email === $email ? 'New email must be different from current email'
                : 'An account with this email already exists'], 400);
        }
        if ($request->isMethod('POST')) {
            if (RateLimiter::hit('email-change-user:'.$user->id, 3600) > 3
                || RateLimiter::hit('email-change-to:'.hash('sha256', $email), 3600) > 5) {
                return $this->error(5900, 'RATE_LIMIT_EXCEEDED', 429);
            }
            $result = $changes->issueFor($session, $email, true);
            return $result->isSuccessful() ? response()->json(['message' => 'Verification code sent to email']) : $result;
        }
        $code = $request->input('code');
        if (!is_string($code) || trim($code) === '') {
            return response()->json(['error' => 'Verification code is required'], 400);
        }
        $result = $changes->consumeFor($session, $email, trim($code), true);
        return $result->isSuccessful() ? response()->json(BrowserIdentity::serialize($user->fresh())) : $result;
    }

    private function error(int $code, string $message, int $status = 400): JsonResponse
    {
        return response()->json(['error_code' => $code, 'error_message' => $message], $status);
    }
}
