<?php

namespace App\Http;

use App\Auth\AuthenticationRate;
use App\Auth\BrowserIdentity;
use App\Auth\DjangoPassword;
use App\Auth\CreateAccount;
use App\Auth\PasswordStrength;
use Illuminate\Database\UniqueConstraintViolationException;
use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\Auth\ReturnPath;
use App\Instance\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Auth\MemberLogin;
use Symfony\Component\HttpFoundation\Cookie;

final class NativeMemberController
{
    public function session(MemberSession $session): JsonResponse
    {
        $user = $session->user();
        return response()->json($user
            ? ['is_authenticated' => true, 'user' => BrowserIdentity::serialize($user)]
            : ['is_authenticated' => false], headers: ['Cache-Control' => 'no-store']);
    }

    public function me(MemberSession $session): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        return response()->json(BrowserIdentity::serialize($user), headers: ['Cache-Control' => 'no-store']);
    }

    public function emailCheck(Request $request): JsonResponse
    {
        if (AuthenticationRate::exceeded($request, 'member-auth')) {
            return response()->json(['error_code' => 5900, 'error_message' => 'RATE_LIMIT_EXCEEDED'], 429);
        }
        if (!DB::table('instances')->whereNull('deleted_at')->latest('created_at')->value('is_setup_done')) {
            return response()->json(['error_code' => 5000, 'error_message' => 'INSTANCE_NOT_CONFIGURED'], 400);
        }
        $email = $request->input('email');
        if (!is_string($email) || trim($email) === '') {
            return response()->json(['error_code' => 5010, 'error_message' => 'EMAIL_REQUIRED'], 400);
        }
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['error_code' => 5005, 'error_message' => 'INVALID_EMAIL'], 400);
        }
        $user = PlaneUser::where('email', $email)->first();
        $values = Settings::read(['EMAIL_HOST' => config('instance.flags.EMAIL_HOST'), 'ENABLE_MAGIC_LINK_LOGIN' => config('instance.flags.ENABLE_MAGIC_LINK_LOGIN')]);
        $magic = (!$user || $user->is_password_autoset) && $values['EMAIL_HOST'] && (string) $values['ENABLE_MAGIC_LINK_LOGIN'] === '1';
        return response()->json(['existing' => $user !== null, 'status' => $magic ? 'MAGIC_CODE' : 'CREDENTIAL']);
    }

    public function password(Request $request, MemberSession $session): RedirectResponse
    {
        $signup = $request->is('*/sign-up');
        $space = $request->is('auth/spaces/*');
        $base = rtrim(config($space ? 'plane.space_url' : 'plane.web_url', config('app.url')), '/');
        $path = ReturnPath::local($request->input('next_path'));
        $query = $path !== '' ? ['next_path' => $path] : [];
        $error = static function (int $code, string $message, ?string $email = null) use ($base, $query): RedirectResponse {
            $params = $query + ['error_code' => $code, 'error_message' => $message];
            if ($email !== null) {
                $params['email'] = $email;
            }
            return redirect()->away($base.'/?'.http_build_query($params));
        };

        if (AuthenticationRate::exceeded($request, 'member-auth')) {
            return $error(5900, 'RATE_LIMIT_EXCEEDED');
        }
        if (!DB::table('instances')->whereNull('deleted_at')->latest('created_at')->value('is_setup_done')) {
            return $error(5000, 'INSTANCE_NOT_CONFIGURED');
        }
        $email = $request->input('email');
        $password = $request->input('password');
        if (!is_string($email) || $email === '' || !is_string($password) || $password === '') {
            return $error($signup ? 5040 : 5070, $signup ? 'REQUIRED_EMAIL_PASSWORD_SIGN_UP' : 'REQUIRED_EMAIL_PASSWORD_SIGN_IN', is_string($email) ? $email : 'False');
        }
        $email = mb_strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $error($signup ? 5045 : 5075, $signup ? 'INVALID_EMAIL_SIGN_UP' : 'INVALID_EMAIL_SIGN_IN', $email);
        }
        $flags = Settings::read(['ENABLE_EMAIL_PASSWORD' => config('instance.flags.ENABLE_EMAIL_PASSWORD'),
            'ENABLE_SIGNUP' => config('instance_defaults.ENABLE_SIGNUP.value', '1')]);
        if ((string) $flags['ENABLE_EMAIL_PASSWORD'] === '0') {
            return $error(5056, 'EMAIL_PASSWORD_AUTHENTICATION_DISABLED');
        }

        return DB::transaction(function () use ($request, $email, $password, $session, $space, $base, $query, $path, $error, $signup, $flags) {
            $user = PlaneUser::where('email', $email)->lockForUpdate()->first();
            if ($signup) {
                if ($user) {
                    return $error(5030, 'USER_ALREADY_EXIST', $email);
                }
                if ((string) $flags['ENABLE_SIGNUP'] === '0' && !$this->hasInvitation($request, $email)) {
                    return $error(5015, 'SIGNUP_DISABLED', $email);
                }
                if (!PasswordStrength::accepts($password)) {
                    return $error(5021, 'PASSWORD_TOO_WEAK', $email);
                }
                try {
                    $user = DB::transaction(fn () => CreateAccount::withPassword($email, DjangoPassword::encode($password), '', '', ''));
                } catch (UniqueConstraintViolationException $exception) {
                    if (!PlaneUser::where('email', $email)->exists()) {
                        throw $exception;
                    }
                    return $error(5030, 'USER_ALREADY_EXIST', $email);
                }
            } elseif (!$user) {
                return $error(5060, 'USER_DOES_NOT_EXIST', $email);
            }
            if (!$signup && !DjangoPassword::matches($password, $user->getAuthPassword())) {
                return $error(5065, 'AUTHENTICATION_FAILED_SIGN_IN', $email);
            }
            if (!$user->is_active && $user->last_logout_time !== null) {
                return $error(5019, 'USER_ACCOUNT_DEACTIVATED', $email);
            }
            if ($user->is_bot) {
                return $error(5017, 'BOT_USER_LOGIN_FORBIDDEN', $email);
            }
            $cookie = MemberLogin::issue($user, 'email', $request, $session);
            $location = $space ? ReturnPath::spaceDestination($path) : $base.'/'.($query ? '?'.http_build_query($query) : '');
            return redirect()->away($location)->withCookie($cookie);
        });
    }

    private function hasInvitation(Request $request, string $email): bool
    {
        $id = $request->input('invitation_id');
        $proof = $request->input('invitation_token');
        if (!is_string($id) || !\Illuminate\Support\Str::isUuid($id) || !is_string($proof) || $proof === '') {
            return false;
        }
        $token = \App\Workspaces\InvitationLifetime::active(DB::table('workspace_member_invites as i'),'i')->join('workspaces as w', 'w.id', '=', 'i.workspace_id')
            ->where('i.id', $id)->where('i.email', $email)->whereNull('i.deleted_at')
            ->whereNull('i.responded_at')->whereNull('w.deleted_at')->value('i.token');
        return is_string($token) && hash_equals($token, $proof);
    }

    public function signOut(Request $request, MemberSession $session): RedirectResponse
    {
        DB::transaction(function () use ($request, $session): void {
            $user = $session->lockedUser();
            if ($user) {
                $user->forceFill(['last_logout_time' => now(), 'last_logout_ip' => $request->ip()])->save();
            }
            $session->revoke();
        });
        $base = config($request->is('auth/spaces/*') ? 'plane.space_url' : 'plane.web_url', config('app.url'));
        $next = $request->is('auth/spaces/*') ? ReturnPath::local($request->input('next_path')) : '';
        $destination = $next === '' ? $base : rtrim($base, '/').'/?'.http_build_query(['next_path' => $next]);
        return redirect()->away($destination)->withCookie(Cookie::create(MemberSession::COOKIE, '', 1, '/',
            config('session.domain'), config('plane.member_cookie_secure'), true));
    }
}
