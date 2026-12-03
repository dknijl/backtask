<?php

namespace App\Auth;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

final class OAuthProvider
{
    private string $authorize;
    private string $token;
    private string $profile;
    private string $scope;
    private string $organization;

    public function __construct(
        public readonly string $name,
        #[\SensitiveParameter] private array $config,
        private string $redirect,
    ) {
        $configured = match ($name) {
            'google', 'github', 'gitlab', 'gitea' => strtoupper($name).'_NOT_CONFIGURED',
            default => throw new OAuthFailure('OAUTH_NOT_CONFIGURED'),
        };
        foreach (['client_id', 'client_secret'] as $key) {
            if (($config['enabled'] ?? false) !== true || !is_string($config[$key] ?? null) || $config[$key] === '') {
                throw new OAuthFailure($configured);
            }
        }
        $host = '';
        if (in_array($name, ['gitlab', 'gitea'], true)) {
            $host = rtrim(is_string($config['host'] ?? null) ? $config['host'] : '', '/');
            if (!self::isHttpUrl($host)) {
                throw new OAuthFailure($configured);
            }
        }
        if (!self::isHttpUrl($redirect) || parse_url($redirect, PHP_URL_PATH) !== "/auth/{$name}/callback/") {
            throw new OAuthFailure($configured);
        }
        $this->organization = $name === 'github' && is_string($config['organization'] ?? null) ? $config['organization'] : '';
        [$this->authorize, $this->token, $this->profile, $this->scope] = match ($name) {
            'google' => ['https://accounts.google.com/o/oauth2/v2/auth', 'https://oauth2.googleapis.com/token',
                'https://www.googleapis.com/oauth2/v2/userinfo', 'https://www.googleapis.com/auth/userinfo.email https://www.googleapis.com/auth/userinfo.profile'],
            'github' => ['https://github.com/login/oauth/authorize', 'https://github.com/login/oauth/access_token',
                'https://api.github.com/user', 'read:user user:email'.($this->organization !== '' ? ' read:org' : '')],
            'gitlab' => [$host.'/oauth/authorize', $host.'/oauth/token', $host.'/api/v4/user', 'read_user'],
            'gitea' => [$host.'/login/oauth/authorize', $host.'/login/oauth/access_token', $host.'/api/v1/user', 'openid email profile read:user'],
        };
    }

    private static function isHttpUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            && !empty($parts['host']) && !array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts))
            && !preg_match('/[\x00-\x20\x7f\\\\]/', $url);
    }

    public function failure(): OAuthFailure
    {
        return new OAuthFailure(strtoupper($this->name).'_OAUTH_PROVIDER_ERROR');
    }

    public function configurationTag(): string
    {
        return hash_hmac('sha256', serialize([$this->authorize, $this->config['client_id'],
            $this->config['client_secret'], $this->organization, $this->redirect]), config('app.key'));
    }

    public function authorizationUrl(string $state, string $verifier): string
    {
        $params = [
            'client_id' => $this->config['client_id'], 'redirect_uri' => $this->redirect, 'response_type' => 'code',
            'scope' => $this->scope, 'state' => $state, 'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ];
        if ($this->name === 'google') {
            $params += ['access_type' => 'offline', 'prompt' => 'consent'];
        }
        return $this->authorize.'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private function channel(): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5);
    }

    public function exchange(#[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier): array
    {
        try {
            $response = $this->channel()->asForm()->post($this->token, [
                'client_id' => $this->config['client_id'], 'client_secret' => $this->config['client_secret'],
                'redirect_uri' => $this->redirect, 'code' => $code,
                'grant_type' => 'authorization_code', 'code_verifier' => $verifier,
            ]);
            $token = $response->json('access_token');
            if (!$response->successful() || !is_string($token) || $token === '' || preg_match('/[[:cntrl:]]/', $token)) {
                throw $this->failure();
            }
            $http = $this->channel()->withToken($token);
            $profile = $this->getJson($http, $this->profile);
            $subject = $profile['id'] ?? null;
            if ((!is_string($subject) && !is_int($subject)) || (string) $subject === '' || strlen((string) $subject) > 255) {
                throw $this->failure();
            }
            $email = $this->verifiedEmail($http, $profile);
            if (!is_string($email) || trim($email) === '' || mb_strlen($email) > 255) {
                throw new OAuthFailure('INVALID_EMAIL');
            }
            $firstName = match ($this->name) {
                'google' => $profile['given_name'] ?? '',
                'gitea' => ($profile['full_name'] ?? '') ?: ($profile['login'] ?? ''),
                default => $profile['name'] ?? '',
            };
            $expiresIn = $response->json('expires_in');
            $refreshExpires = $response->json('refresh_token_expired_at');
            $refreshIn = $response->json('refresh_token_expires_in');
            return [
                'identity' => ['issuer' => $this->authorize, 'subject' => (string) $subject, 'email' => trim($email),
                    'first_name' => is_string($firstName) ? mb_substr($firstName, 0, 255) : '',
                    'last_name' => mb_substr(self::text($profile, 'family_name'), 0, 255),
                    'avatar' => self::text($profile, $this->name === 'google' ? 'picture' : 'avatar_url')],
                'tokens' => ['access_token' => $token, 'refresh_token' => $response->json('refresh_token'),
                    'id_token' => $response->json('id_token') ?? '',
                    'access_token_expired_at' => is_numeric($expiresIn) ? now()->addSeconds((int) $expiresIn)->toIso8601String() : null,
                    'refresh_token_expired_at' => is_numeric($refreshIn) ? now()->addSeconds((int) $refreshIn)->toIso8601String()
                        : (is_numeric($refreshExpires) ? gmdate(DATE_ATOM, (int) $refreshExpires) : null)],
            ];
        } catch (ConnectionException) {
            // An upstream response or exception can include codes or tokens. Only the public error code crosses the bridge.
            throw $this->failure();
        }
    }

    private static function text(array $profile, string $key): string
    {
        return is_string($profile[$key] ?? null) ? $profile[$key] : '';
    }

    private function getJson(PendingRequest $http, string $url): array
    {
        $response = $http->get($url);
        if (!$response->successful() || !is_array($data = $response->json())) {
            throw $this->failure();
        }
        return $data;
    }

    private function verifiedEmail(PendingRequest $http, array $profile): mixed
    {
        if ($this->name === 'google' || $this->name === 'gitlab') {
            $verified = $this->name === 'google' ? ($profile['verified_email'] ?? false) === true
                : self::text($profile, 'confirmed_at') !== '';
            if (!$verified) {
                throw new OAuthFailure('OAUTH_PROVIDER_UNVERIFIED_EMAIL');
            }
            return $profile['email'] ?? null;
        }

        if ($this->organization !== '') {
            $login = self::text($profile, 'login');
            if ($login === '') {
                throw $this->failure();
            }
            $membership = $http->get('https://api.github.com/orgs/'.rawurlencode($this->organization).'/memberships/'.rawurlencode($login));
            if (!$membership->ok() || $membership->json('state') !== 'active') {
                throw new OAuthFailure('GITHUB_USER_NOT_IN_ORG');
            }
        }
        $fallback = null;
        foreach ($this->getJson($http, $this->profile.'/emails') as $address) {
            if (!is_array($address) || ($address['verified'] ?? false) !== true || !is_string($address['email'] ?? null)) {
                continue;
            }
            if (($address['primary'] ?? false) === true) {
                return $address['email'];
            }
            if ($this->name === 'gitea') {
                $fallback ??= $address['email'];
            }
        }
        return $fallback ?? throw new OAuthFailure('OAUTH_PROVIDER_UNVERIFIED_EMAIL');
    }
}
