<?php

namespace App\Http;

use App\Auth\PlaneUser;
use App\Auth\AuthenticationRate;
use App\Auth\DjangoPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

final class AdminSessionController
{
    private const ERRORS = [
        'INSTANCE_NOT_CONFIGURED' => 5000,
        'INVALID_ADMIN_EMAIL' => 5160,
        'REQUIRED_ADMIN_EMAIL_PASSWORD' => 5170,
        'ADMIN_AUTHENTICATION_FAILED' => 5175,
        'ADMIN_USER_DOES_NOT_EXIST' => 5185,
        'ADMIN_USER_DEACTIVATED' => 5190,
        'RATE_LIMIT_EXCEEDED' => 5900,
    ];

    public function csrf(Request $request): JsonResponse
    {
        return response()->json(['csrf_token' => $request->session()->token()], headers: ['Cache-Control' => 'no-store']);
    }

    public function signIn(Request $request): RedirectResponse
    {
        if (AuthenticationRate::exceeded($request, 'admin-sign-in')) {
            return $this->error('RATE_LIMIT_EXCEEDED');
        }
        $instance = PlaneUser::currentInstance();
        if ($instance === null) {
            return $this->error('INSTANCE_NOT_CONFIGURED');
        }
        $email = $request->post('email');
        $password = $request->post('password');
        if (!is_string($email) || $email === '' || !is_string($password) || $password === '') {
            return $this->error('REQUIRED_ADMIN_EMAIL_PASSWORD');
        }
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->error('INVALID_ADMIN_EMAIL', $email);
        }

        $user = PlaneUser::where('email', $email)->first();
        if (!$user) {
            return $this->error('ADMIN_USER_DOES_NOT_EXIST', $email);
        }
        if (!$user->is_active && !$user->is_bot) {
            return $this->error('ADMIN_USER_DEACTIVATED');
        }
        if (!$user->mayAdminister($instance) || !DjangoPassword::matches($password, $user->getAuthPassword())) {
            return $this->error('ADMIN_AUTHENTICATION_FAILED', $email);
        }

        $now = now();
        $user->forceFill([
            'last_active' => $now, 'last_login_time' => $now, 'last_login' => $now,
            'last_login_ip' => $request->ip(), 'last_login_uagent' => $request->userAgent() ?? '',
            'token_updated_at' => $now, 'token' => bin2hex(random_bytes(32)),
        ])->save();
        Auth::guard('admin')->login($user);
        $request->session()->put('admin_expires_at', $now->timestamp + config('plane.session_age'));

        return redirect()->away(config('plane.admin_url').'general/');
    }

    public function signOut(Request $request): RedirectResponse
    {
        if ($user = $this->authenticatedAdmin($request->session())) {
            $user->forceFill(['last_logout_time' => now(), 'last_logout_ip' => $request->ip()])->save();
        }
        Auth::guard('admin')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->away(config('plane.admin_url'));
    }

    public function introspect(Request $request): JsonResponse
    {
        $cookie = $request->cookie(config('session.cookie'));
        $session = new Store(config('session.cookie'), Session::driver()->getHandler(), serialization: 'json');
        if (!is_string($cookie) || !$session->isValidId($cookie)) {
            return $this->bridgeResponse([], 401);
        }

        $session->setId($cookie);
        $session->start();
        $user = $this->authenticatedAdmin($session);
        if (!$user) {
            return $this->bridgeResponse([], 401);
        }

        return $this->bridgeResponse([
            'user_id' => $user->getKey(), 'audience' => 'instance-admin',
            'expires_at' => $session->get('admin_expires_at'),
        ], 200);
    }

    public function authenticatedAdmin(Store $session): ?PlaneUser
    {
        $guard = Auth::guard('admin');
        $id = $session->get($guard->getName());
        $tag = $session->get('password_hash_admin');
        $expiresAt = $session->get('admin_expires_at');
        if (!is_string($id) || !is_string($tag) || !is_int($expiresAt) || $expiresAt <= now()->timestamp) {
            return null;
        }
        $user = PlaneUser::find($id);
        if (!$user || !hash_equals($guard->hashPasswordForCookie($user->getAuthPassword()), $tag)) {
            return null;
        }

        return $user->mayAdminister(PlaneUser::currentInstance()) ? $user : null;
    }

    private function bridgeResponse(array $data, int $status): JsonResponse
    {
        return response()->json($data, $status, ['Cache-Control' => 'no-store']);
    }

    private function error(string $message, ?string $email = null): RedirectResponse
    {
        $query = ['error_code' => self::ERRORS[$message], 'error_message' => $message];
        if ($email !== null) {
            $query['email'] = $email;
        }

        return redirect()->away(config('plane.admin_url').'?'.http_build_query($query));
    }

}
