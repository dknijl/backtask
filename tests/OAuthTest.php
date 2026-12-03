<?php

namespace Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Rewrite\NativeDatabaseTestCase;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\Attributes\DataProvider;

final class OAuthTest extends NativeDatabaseTestCase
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

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('instances')->update(['is_setup_done' => true]);
        config(['plane_mail.use_instance_settings' => false, 'instance.oauth_origin' => 'https://plane.test',
            'plane.space_url' => 'https://plane.test/spaces', 'instance_defaults.ENABLE_SIGNUP.value' => '1']);
        foreach (array_keys(self::URLS) as $name) {
            $prefix = strtoupper($name);
            config(["instance_defaults.IS_{$prefix}_ENABLED.value" => '1',
                "instance_defaults.{$prefix}_CLIENT_ID.value" => 'local-client',
                "instance_defaults.{$prefix}_CLIENT_SECRET.value" => 'local-secret',
                "instance_defaults.{$prefix}_HOST.value" => 'http://git.lan:8080/sub/',
                'instance_defaults.GITHUB_ORGANIZATION_ID.value' => 'plane-org']);
        }
    }

    private function begin(string $provider): array
    {
        $start = $this->get("/auth/spaces/$provider/?next_path=/board/1")->assertRedirect();
        [$url, $query] = explode('?', $start->headers->get('Location'));
        self::assertSame(self::URLS[$provider][0], $url);
        parse_str($query, $params);
        self::assertSame("https://plane.test/auth/$provider/callback/", $params['redirect_uri']);
        self::assertSame('S256', $params['code_challenge_method']);
        self::assertSame('local-client', $params['client_id']);
        self::assertStringNotContainsString('local-secret', $query);
        $cookie = $start->getCookie('plane_oauth_'.$provider, false)->getValue();
        return ['provider'=>$provider, 'state'=>$params['state'], 'binding'=>$cookie,
            'challenge'=>$params['code_challenge'], 'redirect_uri'=>$params['redirect_uri']];
    }

    private function finishOAuth(array $flow, ?string $code = 'local-code')
    {
        $provider = $flow['provider'];
        return $this->call('GET', "/auth/$provider/callback/", ['state'=>$flow['state'], 'code'=>$code],
            ['plane_oauth_'.$provider=>$flow['binding']]);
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
        $this->fixtures($provider);
        $this->finishOAuth($flow)->assertRedirect('https://plane.test/spaces/board/1')->assertCookie('plane_user_session');
        $this->assertDatabaseHas('users', ['email'=>'user@plane.test','is_email_verified'=>true]);
        $this->assertDatabaseHas('accounts', ['provider'=>$provider,'provider_account_id'=>'123']);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request->url() === self::URLS[$provider][1]
            && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $flow['challenge']
            && $request['client_secret'] === 'local-secret' && $request['code'] === 'local-code' && $request['redirect_uri'] === $flow['redirect_uri']);
        Http::assertSent(fn (Request $request) => $request->url() === self::URLS[$provider][2] && $request->hasHeader('Authorization', 'Bearer local-access'));
        $this->finishOAuth($flow)->assertRedirectContains(strtoupper($provider).'_OAUTH_PROVIDER_ERROR');
    }

    #[DataProvider('providers')]
    public function test_unverified_email_and_disabled_config(string $provider): void
    {
        $flow = $this->begin($provider);
        $this->fixtures($provider, verified: false);
        $this->finishOAuth($flow)->assertRedirectContains('OAUTH_PROVIDER_UNVERIFIED_EMAIL')->assertCookieMissing('plane_user_session');
        config(['instance_defaults.IS_'.strtoupper($provider).'_ENABLED.value'=>'0']);
        $this->get("/auth/$provider/")->assertRedirectContains(strtoupper($provider).'_NOT_CONFIGURED');
    }

    public function test_browser_provider_issuer_and_expiry_are_bound_to_the_flow(): void
    {
        $flow = $this->begin('gitlab');
        $this->finishOAuth(array_replace($flow, ['provider'=>'gitea']))->assertRedirectContains('GITEA_OAUTH_PROVIDER_ERROR');
        $this->finishOAuth(array_replace($flow, ['binding'=>'invalid']))->assertRedirectContains('GITLAB_OAUTH_PROVIDER_ERROR');
        config(['instance_defaults.GITLAB_HOST.value'=>'http://other.lan']);
        $this->finishOAuth($flow)->assertRedirectContains('GITLAB_OAUTH_PROVIDER_ERROR');
        config(['instance_defaults.GITLAB_HOST.value'=>'http://git.lan:8080/sub/']);
        $this->travel(11)->minutes();
        $this->finishOAuth($flow)->assertRedirectContains('GITLAB_OAUTH_PROVIDER_ERROR');
        Http::assertNothingSent();
    }

    public function test_provider_decline_consumes_state_and_returns_safe_destination(): void
    {
        $flow = $this->begin('google');
        $this->finishOAuth($flow, null)->assertRedirectContains('next_path=%2Fboard%2F1');
        $this->finishOAuth($flow)->assertRedirectContains('GOOGLE_OAUTH_PROVIDER_ERROR');
        Http::assertNothingSent();
    }

    public function test_upstream_error_does_not_release_token_or_follow_redirect(): void
    {
        $records = new TestHandler();
        Log::channel()->getLogger()->pushHandler($records);
        $flow = $this->begin('github');
        Http::fake([self::URLS['github'][1] => Http::response('fixture-secret-response', 302, ['Location'=>'http://different.invalid/'])]);
        $response = $this->finishOAuth($flow)->assertRedirectContains('GITHUB_OAUTH_PROVIDER_ERROR')->assertCookieMissing('plane_user_session');
        Http::assertSentCount(1);
        $output = $response->getContent().json_encode($records->getRecords(), JSON_THROW_ON_ERROR);
        foreach (['local-secret','fixture-secret-response',$flow['binding'],'local-code'] as $secret) {
            self::assertStringNotContainsString($secret, $output);
        }
    }

    public function test_org_membership_requires_active_membership(): void
    {
        $flow = $this->begin('github');
        $this->fixtures('github', member: false);
        $this->finishOAuth($flow)->assertRedirectContains('GITHUB_USER_NOT_IN_ORG')->assertCookieMissing('plane_user_session');
    }
}
