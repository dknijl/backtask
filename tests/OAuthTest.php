<?php

namespace Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;

final class OAuthTest extends SessionTestCase
{
    private const URLS = [
        'google' => ['https://accounts.google.com/o/oauth2/v2/auth', 'https://oauth2.googleapis.com/token', 'https://www.googleapis.com/oauth2/v2/userinfo'],
        'github' => ['https://github.com/login/oauth/authorize', 'https://github.com/login/oauth/access_token', 'https://api.github.com/user'],
        'gitlab' => ['http://git.lan:8080/sub/oauth/authorize', 'http://git.lan:8080/sub/oauth/token', 'http://git.lan:8080/sub/api/v4/user'],
        'gitea' => ['http://git.lan:8080/sub/login/oauth/authorize', 'http://git.lan:8080/sub/login/oauth/access_token', 'http://git.lan:8080/sub/api/v1/user'],
    ];

    public static function providers(): array
    {
        return array_map(fn ($name) => [$name], array_keys(self::URLS));
    }

    private function payload(string $provider): array
    {
        return [
            'provider' => $provider,
            'config' => ['enabled' => true, 'client_id' => 'local-client', 'client_secret' => 'local-secret',
                'host' => 'http://git.lan:8080/sub/', 'organization' => 'plane-org'],
            'redirect_uri' => "https://plane.test/auth/{$provider}/callback/",
        ];
    }

    private function bridge(string $action, array $data)
    {
        return $this->postJson('/internal/auth/oauth-'.$action, $data, ['Authorization' => 'Bearer test-only-service-token']);
    }

    private function begin(string $provider): array
    {
        $data = $this->payload($provider);
        $result = $this->bridge('start', $data + ['surface' => 'space', 'next_path' => '/board/1'])->assertOk()->json();
        [$url, $query] = explode('?', $result['url']);
        self::assertSame(self::URLS[$provider][0], $url);
        parse_str($query, $params);
        self::assertSame($data['redirect_uri'], $params['redirect_uri']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertSame('local-client', $params['client_id']);
        self::assertStringNotContainsString('local-secret', $query);
        self::assertStringNotContainsString($result['binding'], $query);
        return $data + ['surface' => 'app', 'code' => 'local-code', 'state' => $params['state'], 'binding' => $result['binding'], 'challenge' => $params['code_challenge']];
    }

    private function fixtures(string $provider, bool $verified = true, bool $member = true): void
    {
        Http::preventStrayRequests();
        [, $token, $user] = self::URLS[$provider];
        $email = 'user@plane.test';
        Http::fake([
            $token => Http::response(['access_token' => 'local-access', 'expires_in' => 3600]),
            $user => Http::response(['id' => 123, 'login' => 'octo', 'email' => in_array($provider, ['google', 'gitlab']) ? $email : 'unchecked@plane.test',
                'verified_email' => $verified, 'confirmed_at' => $verified ? '2026-01-01' : null]),
            $user.'/emails' => Http::response([
                ['email' => $email, 'primary' => $provider === 'github', 'verified' => $verified],
            ]),
            'https://api.github.com/orgs/plane-org/memberships/octo' => Http::response(['state' => $member ? 'active' : 'pending']),
        ]);
    }

    #[DataProvider('providers')]
    public function test_verified_provider_and_safe_return_state(string $provider): void
    {
        $flow = $this->begin($provider);
        $this->refreshApplication();
        $this->fixtures($provider);
        $result = $this->bridge('callback', $flow)->assertOk();
        $result->assertJsonPath('identity.email', 'user@plane.test')->assertJsonPath('identity.subject', '123')
            ->assertJsonPath('tokens.access_token', 'local-access')->assertJsonPath('surface', 'space')->assertJsonPath('next_path', '/board/1');
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::URLS[$provider][1]
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $flow['challenge']
            && $request['client_secret'] === 'local-secret' && $request['code'] === 'local-code' && $request['redirect_uri'] === $flow['redirect_uri']);
        Http::assertSent(fn (Request $request) => $request->url() === self::URLS[$provider][2] && $request->hasHeader('Authorization', 'Bearer local-access'));
        $this->bridge('callback', $flow)->assertStatus(422);
    }

    #[DataProvider('providers')]
    public function test_unverified_email_and_disabled_config(string $provider): void
    {
        $flow = $this->begin($provider);
        $this->fixtures($provider, verified: false);
        $this->bridge('callback', $flow)->assertStatus(422)->assertJsonPath('error', 'OAUTH_PROVIDER_UNVERIFIED_EMAIL');
        $flow['config']['enabled'] = false;
        $this->bridge('start', $flow)->assertStatus(422)->assertJsonPath('error', strtoupper($provider).'_NOT_CONFIGURED');
    }

    public function test_binding_provider_issuer_expiry_and_service_authentication(): void
    {
        $flow = $this->begin('gitlab');
        Http::preventStrayRequests();
        $this->bridge('callback', array_merge($flow, ['provider' => 'gitea']))->assertStatus(422);
        $this->bridge('callback', array_merge($flow, ['binding' => str_repeat('b', 64)]))->assertStatus(422);
        $other = $flow;
        $other['config']['host'] = 'http://other.lan';
        $this->bridge('callback', $other)->assertStatus(422);
        $this->travel(11)->minutes();
        $this->bridge('callback', $flow)->assertStatus(422);
        Http::assertNothingSent();
        foreach (['start','callback'] as $action) {
            $this->postJson('/internal/auth/oauth-'.$action, $flow)->assertForbidden();
        }
    }

    public function test_provider_decline_consumes_state_and_returns_only_the_safe_destination(): void
    {
        $flow = $this->begin('google');
        Http::preventStrayRequests();
        $this->bridge('callback', array_merge($flow, ['code' => null]))->assertStatus(422)
            ->assertJsonPath('surface', 'space')->assertJsonPath('next_path', '/board/1');
        $this->bridge('callback', $flow)->assertStatus(422)->assertJsonMissingPath('surface');
        Http::assertNothingSent();
    }

    public function test_upstream_error_does_not_release_token_or_follow_redirect(): void
    {
        $records = new TestHandler();
        Log::channel()->getLogger()->pushHandler($records);
        $flow = $this->begin('github');
        Http::preventStrayRequests();
        Http::fake([self::URLS['github'][1] => Http::response('fixture-secret-response', 302, ['Location' => 'http://different.invalid/'])]);
        $this->bridge('callback', $flow)->assertStatus(422)->assertExactJson([
            'surface' => 'space', 'next_path' => '/board/1', 'error' => 'GITHUB_OAUTH_PROVIDER_ERROR',
        ]);
        Http::assertSentCount(1);
        $output = json_encode($records->getRecords(), JSON_THROW_ON_ERROR);
        foreach (['local-secret', 'fixture-secret-response', $flow['binding'], 'local-code'] as $sensitive) {
            self::assertStringNotContainsString($sensitive, $output);
        }
    }

    public function test_org_membership_requires_active_membership(): void
    {
        $flow = $this->begin('github');
        $this->fixtures('github', member: false);
        $this->bridge('callback', $flow)->assertStatus(422)->assertJsonPath('error', 'GITHUB_USER_NOT_IN_ORG');
    }
}
