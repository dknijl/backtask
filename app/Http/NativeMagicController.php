<?php

namespace App\Http;

use App\Auth\AuthenticationRate;
use App\Auth\CreateAccount;
use App\Auth\MemberLogin;
use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\Auth\ReturnPath;
use App\Instance\Settings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class NativeMagicController
{
    public function issue(Request $request, MagicCodeController $codes): JsonResponse
    {
        $email = $this->email($request);
        $error = $this->unavailable($request);
        if ($error || $email === null) {
            [$code, $message] = $error ?? [5005, 'INVALID_EMAIL'];
            return response()->json(['error_code' => $code, 'error_message' => $message], $code === 5900 ? 429 : 400);
        }
        if ($codes->issueFor($email, $this->epoch(), 'laravel')->getStatusCode() === 429) {
            $new = !PlaneUser::where('email', $email)->exists();
            return response()->json(['error_code' => $new ? 5102 : 5100,
                'error_message' => 'EMAIL_CODE_ATTEMPT_EXHAUSTED_SIGN_'.($new ? 'UP' : 'IN'), 'email' => $email], 400);
        }
        return response()->json(['key' => 'magic_'.$email]);
    }

    public function redeem(Request $request, MagicCodeController $codes, MemberSession $session): RedirectResponse
    {
        $signup = $request->is('*/magic-sign-up');
        $email = $this->email($request);
        $site = rtrim(config($request->is('auth/spaces/*') ? 'plane.space_url' : 'plane.web_url'), '/');
        $path = ReturnPath::local($request->input('next_path'));
        $error = static function (int $code, string $message) use ($email, $site, $path): RedirectResponse {
            $query = ['error_code' => $code, 'error_message' => $message, 'email' => $email];
            if ($path !== '') {
                $query['next_path'] = $path;
            }
            return redirect()->away($site.'/?'.http_build_query($query));
        };
        if ($reason = $this->unavailable($request)) {
            return $error(...$reason);
        }
        $suffix = $signup ? 'UP' : 'IN';
        if (!$email || !is_string($request->input('code')) || $request->input('code') === '') {
            return $error($signup ? 5055 : 5085, 'MAGIC_SIGN_'.$suffix.'_EMAIL_CODE_REQUIRED');
        }
        return DB::transaction(function () use ($request, $email, $session, $path, $site, $codes, $error, $signup, $suffix) {
            $user = PlaneUser::where('email', $email)->lockForUpdate()->first();
            if ($signup && $user) {
                return $error(5030, 'USER_ALREADY_EXIST');
            }
            if (!$signup && !$user) {
                return $error(5060, 'USER_DOES_NOT_EXIST');
            }
            $flags = Settings::read(['ENABLE_SIGNUP' => config('instance_defaults.ENABLE_SIGNUP.value', '1')]);
            if ($signup && (string) $flags['ENABLE_SIGNUP'] === '0' && !\App\Workspaces\InvitationLifetime::active(DB::table('workspace_member_invites'))
                ->whereNull('deleted_at')->whereNull('responded_at')->where('email', $email)->exists()) {
                return $error(5015, 'SIGNUP_DISABLED');
            }
            if ($user?->is_bot || ($user && !$user->is_active && $user->last_logout_time)) {
                return $user->is_bot ? $error(5017, 'BOT_USER_LOGIN_FORBIDDEN') : $error(5019, 'USER_ACCOUNT_DEACTIVATED');
            }
            $result = $codes->consumeFor($email, $this->epoch(), trim($request->input('code')));
            if (!$result->isSuccessful()) {
                [$code, $message] = match ($result->getStatusCode()) {
                    401 => [$signup ? 5092 : 5090, 'INVALID_MAGIC_CODE'],
                    429 => [$signup ? 5102 : 5100, 'EMAIL_CODE_ATTEMPT_EXHAUSTED'],
                    default => [$signup ? 5097 : 5095, 'EXPIRED_MAGIC_CODE'],
                };
                return $error($code, $message.'_SIGN_'.$suffix);
            }
            if (!$user) {
                $user = CreateAccount::withPassword($email, '!'.bin2hex(random_bytes(20)), '', '', '');
                $user->is_password_autoset = true;
            }
            $user->is_email_verified = true;
            $cookie = MemberLogin::issue($user, 'magic-code', $request, $session);
            $location = $request->is('auth/spaces/*') ? ReturnPath::spaceDestination($path) : $site.($path ?: '/');
            return redirect()->away($location)->withCookie($cookie);
        }, 3);
    }

    private function epoch(): string
    {
        return hash('sha256', config('instance.session_epoch'));
    }

    private function email(Request $request): ?string
    {
        $email = $request->input('email');
        $email = is_string($email) ? mb_strtolower(trim($email)) : '';
        return filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 255 ? $email : null;
    }

    private function unavailable(Request $request): ?array
    {
        if (AuthenticationRate::exceeded($request, 'member-auth')) {
            return [5900, 'RATE_LIMIT_EXCEEDED'];
        }
        if (!DB::table('instances')->whereNull('deleted_at')->latest('created_at')->value('is_setup_done')) {
            return [5000, 'INSTANCE_NOT_CONFIGURED'];
        }
        $flags = Settings::read(['EMAIL_HOST' => config('instance.flags.EMAIL_HOST'),
            'ENABLE_MAGIC_LINK_LOGIN' => config('instance.flags.ENABLE_MAGIC_LINK_LOGIN')]);
        if (!$flags['EMAIL_HOST']) {
            return [5025, 'SMTP_NOT_CONFIGURED'];
        }
        return (string) $flags['ENABLE_MAGIC_LINK_LOGIN'] === '0' ? [5016, 'MAGIC_LINK_LOGIN_DISABLED'] : null;
    }
}
