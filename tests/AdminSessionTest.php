<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

final class AdminSessionTest extends SessionTestCase
{
    private const ADMIN = '/api/instances/admins/';
    private const BRIDGE = '/internal/auth/admin-session';
    private const COOKIE = 'plane_admin_session';

    public function test_rotated_cookie_introspects_without_writes_and_logout_revokes_it(): void
    {
        [$token, $anonymousCookie] = $this->csrf();
        $cookie = $this->signIn($token, $anonymousCookie);
        $this->bridge($anonymousCookie)->assertUnauthorized();
        $before = DB::table('laravel_admin_sessions')->get()->toArray();
        $response = $this->bridge($cookie)->assertOk()->assertJsonPath('user_id', self::USER)
            ->assertJsonPath('audience', 'instance-admin');
        $this->assertIsInt($response->json('expires_at'));
        $this->assertGreaterThan(time(), $response->json('expires_at'));
        $this->assertEmpty($response->headers->getCookies());
        $this->assertEquals($before, DB::table('laravel_admin_sessions')->get()->toArray());
        $this->bridge($cookie, 'wrong-service')->assertForbidden();
        $this->bridge('invalid-cookie')->assertUnauthorized();
        $this->http('POST', self::BRIDGE, [], ['session-id' => $cookie], [
            'HTTP_AUTHORIZATION' => 'Bearer test-only-service-token',
        ])->assertUnauthorized();
        $this->http('POST', self::ADMIN.'sign-out/', [], [self::COOKIE => $cookie])->assertStatus(419);
        [$token, $cookie] = $this->csrf($cookie);
        $this->http('POST', self::ADMIN.'sign-out/', ['csrfmiddlewaretoken' => $token], [self::COOKIE => $cookie])
            ->assertRedirect('https://plane.test/god-mode/');
        $this->bridge($cookie)->assertUnauthorized();
    }

    #[DataProvider('revocations')]
    public function test_current_database_state_revokes_session(string $table, array $attributes): void
    {
        $cookie = $this->signIn(...$this->csrf());
        DB::table($table)->update($attributes);
        $this->bridge($cookie)->assertUnauthorized();
    }

    public static function revocations(): array
    {
        return [
            'password changed' => ['users', ['password' => self::passwordHash('replacement')]],
            'deactivated' => ['users', ['is_active' => false]],
            'bot' => ['users', ['is_bot' => true]],
            'demoted' => ['instance_admins', ['role' => 5]],
            'revoked' => ['instance_admins', ['deleted_at' => '2020-01-01']],
            'instance deleted' => ['instances', ['deleted_at' => '2020-01-01']],
        ];
    }

    public function test_only_configured_origins_can_read_csrf_with_credentials(): void
    {
        $this->http('GET', self::ADMIN.'csrf/', server: ['HTTP_ORIGIN' => 'https://plane.test'])
            ->assertHeader('Access-Control-Allow-Origin', 'https://plane.test')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
        $response = $this->http('GET', self::ADMIN.'csrf/', server: ['HTTP_ORIGIN' => 'https://outside.test']);
        $this->assertNotContains($response->headers->get('Access-Control-Allow-Origin'), ['*', 'https://outside.test']);
    }

    public function test_expired_session_is_rejected(): void
    {
        $cookie = $this->signIn(...$this->csrf());
        $this->travel(61)->minutes();
        $this->bridge($cookie)->assertUnauthorized();
    }

    public function test_missing_csrf_wrong_password_and_non_admin_do_not_sign_in(): void
    {
        [$token, $cookie] = $this->csrf();
        $input = ['email' => 'admin@example.test', 'password' => 'original-password'];
        $this->http('POST', self::ADMIN.'sign-in/', $input, [self::COOKIE => $cookie])->assertStatus(419);
        foreach (['incorrect', 'non-admin'] as $case) {
            $input['password'] = $case === 'incorrect' ? 'bad' : 'original-password';
            if ($case === 'non-admin') {
                DB::table('instance_admins')->delete();
            }
            $this->http('POST', self::ADMIN.'sign-in/', $input + ['_token' => $token], [self::COOKIE => $cookie])
                ->assertRedirectContains('error_message=ADMIN_AUTHENTICATION_FAILED');
            $this->bridge($cookie)->assertUnauthorized();
        }
    }

    public function test_sign_in_is_throttled_across_sessions(): void
    {
        for ($i = 1; $i <= 11; ++$i) {
            [$token, $cookie] = $this->csrf();
            $response = $this->http('POST', self::ADMIN.'sign-in/', ['_token' => $token], [self::COOKIE => $cookie]);
            $response->assertRedirectContains($i === 11 ? 'error_message=RATE_LIMIT_EXCEEDED' : 'error_message=REQUIRED_ADMIN_EMAIL_PASSWORD');
        }
    }

    private function csrf(?string $cookie = null): array
    {
        $response = $this->http('GET', self::ADMIN.'csrf/', [], $cookie ? [self::COOKIE => $cookie] : [])->assertOk();
        $sessionCookie = $response->getCookie(self::COOKIE, false);
        $this->assertTrue($sessionCookie->isHttpOnly());
        $this->assertTrue($sessionCookie->isSecure());
        return [$response->json('csrf_token'), $sessionCookie->getValue()];
    }

    private function signIn(string $token, string $cookie): string
    {
        $response = $this->http('POST', self::ADMIN.'sign-in/', [
            'email' => ' ADMIN@EXAMPLE.TEST ', 'password' => 'original-password', 'csrfmiddlewaretoken' => $token,
        ], [self::COOKIE => $cookie])->assertRedirect('https://plane.test/god-mode/general/');
        return $response->getCookie(self::COOKIE, false)->getValue();
    }

    private function bridge(string $cookie, string $serviceToken = 'test-only-service-token'): TestResponse
    {
        return $this->http('POST', self::BRIDGE, [], [self::COOKIE => $cookie], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$serviceToken,
        ]);
    }

}
