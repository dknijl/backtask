<?php

namespace App\Http;

use App\Auth\MemberLogin;
use App\Auth\MemberSession;
use App\Auth\OAuthFailure;
use App\Auth\OAuthFlow;
use App\Auth\OAuthProvider;
use App\Auth\ReturnPath;
use App\Auth\VerifiedOAuthAccount;
use App\Instance\Settings;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

final class NativeOAuthController
{
    private const CODES = [
        'INSTANCE_NOT_CONFIGURED' => 5000, 'INVALID_EMAIL' => 5005, 'SIGNUP_DISABLED' => 5015,
        'BOT_USER_LOGIN_FORBIDDEN' => 5017, 'USER_ACCOUNT_DEACTIVATED' => 5019, 'OAUTH_NOT_CONFIGURED' => 5104,
        'GOOGLE_NOT_CONFIGURED' => 5105, 'GITHUB_NOT_CONFIGURED' => 5110, 'GITLAB_NOT_CONFIGURED' => 5111,
        'GITEA_NOT_CONFIGURED' => 5112, 'GOOGLE_OAUTH_PROVIDER_ERROR' => 5115, 'GITHUB_OAUTH_PROVIDER_ERROR' => 5120,
        'GITLAB_OAUTH_PROVIDER_ERROR' => 5121, 'GITHUB_USER_NOT_IN_ORG' => 5122, 'GITEA_OAUTH_PROVIDER_ERROR' => 5123,
        'OAUTH_PROVIDER_UNVERIFIED_EMAIL' => 5124,
    ];

    public function handle(Request $request, string $provider, MemberSession $session): RedirectResponse
    {
        $surface = $request->is('auth/spaces/*') ? 'space' : 'app';
        $path = ReturnPath::local($request->query('next_path'));
        $name = 'plane_oauth_'.$provider;
        $finished = false;
        try {
            if (!DB::table('instances')->whereNull('deleted_at')->latest('created_at')->value('is_setup_done')) {
                throw new OAuthFailure('INSTANCE_NOT_CONFIGURED');
            }
            $client = $this->provider($provider);
            if (!$request->is('*/callback')) {
                $start = OAuthFlow::start($client, $surface, $path);
                return redirect()->away($start['url'], headers: $this->headers())
                    ->withCookie($this->bindingCookie($name, $start['binding'], now()->addMinutes(10)->timestamp));
            }
            $state = $request->query('state');
            $binding = $request->cookie($name);
            $flow = OAuthFlow::consume($client, $state, $binding, $surface);
            $finished = true;
            $surface = $flow->surface;
            $path = ReturnPath::local($flow->next_path);
            $result = OAuthFlow::exchange($client, $request->query('code'), $state, $binding);
            $link = static function () use ($client, $result, $request, $session): Cookie {
                $user = VerifiedOAuthAccount::link($client, $result['identity'], $result['tokens']);
                return MemberLogin::issue($user, $client->name, $request, $session);
            };
            try {
                $cookie = DB::transaction($link);
            } catch (UniqueConstraintViolationException) {
                // Another first login can win the insert. Recheck its freshly committed owner and issuer.
                try {
                    $cookie = DB::transaction($link);
                } catch (UniqueConstraintViolationException) {
                    throw $client->failure();
                }
            }
            $origin = rtrim(config('plane.web_url'), '/');
            $location = match (true) {
                $surface === 'space' => ReturnPath::spaceDestination($path),
                $provider === 'gitea' => $origin.($path ?: '/'),
                default => $origin.'/'.($path !== '' ? '?'.http_build_query(['next_path' => $path]) : ''),
            };
            $response = redirect()->away($location, headers: $this->headers())->withCookie($cookie);
        } catch (OAuthFailure $failure) {
            $params = ['error_code' => self::CODES[$failure->getMessage()], 'error_message' => $failure->getMessage()];
            if ($path !== '') {
                $params['next_path'] = $path;
            }
            $origin = rtrim(config($surface === 'space' ? 'plane.space_url' : 'plane.web_url'), '/');
            $response = redirect()->away($origin.'/?'.http_build_query($params), headers: $this->headers());
        }
        return $finished ? $response->withCookie($this->bindingCookie($name, '', 1)) : $response;
    }

    private function provider(string $provider): OAuthProvider
    {
        $prefix = strtoupper($provider);
        $keys = ['enabled' => 'IS_'.$prefix.'_ENABLED', 'client_id' => $prefix.'_CLIENT_ID', 'client_secret' => $prefix.'_CLIENT_SECRET'];
        if (in_array($provider, ['gitlab', 'gitea'], true)) {
            $keys['host'] = $prefix.'_HOST';
        }
        if ($provider === 'github') {
            $keys['organization'] = 'GITHUB_ORGANIZATION_ID';
        }
        $defaults = [];
        foreach ($keys as $key) {
            $defaults[$key] = config('instance_defaults.'.$key.'.value');
        }
        $values = Settings::read($defaults);
        $credentials = array_map(static fn (string $key) => $values[$key], $keys);
        $credentials['enabled'] = (string) $credentials['enabled'] === '1';
        return new OAuthProvider($provider, $credentials, rtrim(config('instance.oauth_origin'), '/').'/auth/'.$provider.'/callback/');
    }

    private function bindingCookie(string $name, string $value, int $expires): Cookie
    {
        return Cookie::create($name, $value, $expires, '/auth', config('session.domain'), config('plane.member_cookie_secure'),
            true, false, Cookie::SAMESITE_LAX);
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer'];
    }
}
