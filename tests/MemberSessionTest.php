<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

final class MemberSessionTest extends SessionTestCase
{
    private const COOKIE = 'plane_user_session';
    private const SERVICE_TOKEN = 'test-only-service-token';

    public function test_django_authorized_member_receives_a_rotating_independent_browser_session(): void
    {
        // Workspace members need no instance-admin role.
        DB::table('instance_admins')->delete();
        $this->bridge('password', ['user_id' => self::USER, 'password' => 'original-password'])->assertNoContent();
        $this->bridge('password', ['user_id' => self::USER, 'password' => 'wrong'])->assertUnauthorized();
        $this->bridge('login', ['user_id' => self::USER, 'credential_tag' => 'wrong'])->assertUnauthorized();
        $cookie = $this->login();
        $before = DB::table('laravel_member_sessions')->get()->toArray();
        $response = $this->bridge('session', cookies: [self::COOKIE => $cookie])->assertOk()
            ->assertJsonPath('user_id', self::USER)->assertJsonPath('audience', 'member');
        $this->assertEqualsWithDelta(now()->addDays(7)->timestamp, $response->json('expires_at'), 2);
        $this->assertEmpty($response->headers->getCookies());
        $this->assertEquals($before, DB::table('laravel_member_sessions')->get()->toArray());

        $this->http('POST', '/internal/auth/admin-session', [], ['plane_admin_session' => $cookie],
            ['HTTP_AUTHORIZATION' => 'Bearer '.self::SERVICE_TOKEN])->assertUnauthorized();
        $otherCookie = $this->login([self::COOKIE => $cookie]);
        $this->bridge('session', cookies: [self::COOKIE => $cookie])->assertUnauthorized();
        $this->bridge('session', cookies: [self::COOKIE => $otherCookie])->assertOk();
        $this->bridge('logout', cookies: [self::COOKIE => $otherCookie])->assertNoContent();
        $this->bridge('session', cookies: [self::COOKIE => $otherCookie])->assertUnauthorized();
        $this->bridge('logout', cookies: [self::COOKIE => $otherCookie])->assertNoContent();
        $this->bridge('logout')->assertNoContent();
    }

    public function test_expired_sessions_and_outdated_credential_tags_fail_closed(): void
    {
        $cookie = $this->login();
        DB::table('users')->update(['password' => self::passwordHash('changed')]);
        $this->bridge('login', $this->grant())->assertUnauthorized();
        $this->bridge('session', cookies: [self::COOKIE => $cookie])->assertUnauthorized();
        DB::table('users')->update(['password' => self::passwordHash('original-password')]);
        $this->travel(8)->days();
        $this->bridge('session', cookies: [self::COOKIE => $cookie])->assertUnauthorized();
    }

    public function test_provisioned_accounts_can_verify_password_only_until_they_are_activated(): void
    {
        DB::table('users')->update(['is_active' => false]);
        $password = ['user_id' => self::USER, 'password' => 'original-password'];
        $this->bridge('password', $password)->assertNoContent();
        $this->bridge('login', $this->grant())->assertUnauthorized();
        DB::table('users')->update(['last_logout_time' => now()]);
        $this->bridge('password', $password)->assertUnauthorized();
        DB::table('users')->update(['is_bot' => true, 'is_active' => true]);
        $this->bridge('password', $password)->assertUnauthorized();
        $this->bridge('login', $this->grant())->assertUnauthorized();
    }

    public function test_change_password_is_bound_to_current_session_and_rotates_other_sessions_out(): void
    {
        DB::table('users')->update(['is_password_autoset' => false]);
        $first = $this->login();
        $second = $this->login();
        $body = ['new_password' => ' new-password-value ', 'old_password' => 'original-password'];
        $this->bridge('change-password', $body)->assertUnauthorized();
        $this->bridge('change-password', ['old_password' => 'bad'] + $body, [self::COOKIE => $first])
            ->assertStatus(422)->assertJsonPath('error_message', 'INCORRECT_OLD_PASSWORD');
        $this->bridge('set-password', $body, [self::COOKIE => $first])
            ->assertStatus(422)->assertJsonPath('error_message', 'PASSWORD_ALREADY_SET');
        $result = $this->bridge('change-password', $body + ['user_id' => 'ignored'], [self::COOKIE => $first])->assertOk();
        $fresh = $result->getCookie(self::COOKIE, false)->getValue();
        $this->bridge('session', cookies: [self::COOKIE => $fresh])->assertOk();
        $this->bridge('session', cookies: [self::COOKIE => $second])->assertUnauthorized();
        $this->bridge('change-password', $body, [self::COOKIE => $first])->assertUnauthorized();
        $this->bridge('password', ['user_id' => self::USER, 'password' => $body['new_password']])->assertNoContent();
    }

    public function test_initial_set_provision_and_operator_password_reset(): void
    {
        $response = $this->bridge('provision-verifier', ['password' => 'initial credential'])->assertOk();
        $encoded = $response->json('encoded');
        self::assertTrue(\App\Auth\DjangoPassword::matches('initial credential', $encoded));
        $first = $this->login();
        $this->bridge('set-password', ['new_password' => 'first new'], [self::COOKIE => $first])->assertOk();
        $operator = ['user_id' => self::USER, 'password' => 'operator replacement'];
        $oldTag = $this->grant()['credential_tag'];
        $this->bridge('operator-password', $operator + ['credential_tag' => $oldTag])->assertUnauthorized();
        $current = DB::table('users')->value('password');
        $this->bridge('operator-password', $operator + ['credential_tag' => hash_hmac('sha256', "admin@example.test\0".$current, self::SERVICE_TOKEN)])
            ->assertNoContent();
        $this->bridge('password', $operator)->assertNoContent();
    }

    public function test_login_proof_binds_exact_email_and_credential_version(): void
    {
        $old = $this->grant();
        DB::table('users')->update(['email' => 'changed@example.test']);
        $this->bridge('login', $old)->assertUnauthorized();
        $old['credential_tag'] = hash_hmac('sha256', "changed@example.test\0".self::passwordHash('original-password'), self::SERVICE_TOKEN);
        $this->bridge('login', $old)->assertOk();
        DB::table('users')->update(['password' => self::passwordHash('different')]);
        $this->bridge('login', $old)->assertUnauthorized();
    }

    public function test_preflight_distinguishes_empty_accounts_from_unmigrated_database(): void
    {
        DB::table('users')->delete();
        foreach ([false, true] as $adminOnly) {
            $this->artisan('plane:auth-preflight', ['--admin-only' => $adminOnly])
                ->expectsOutput('No eligible accounts to inspect.')->assertSuccessful();
        }
        \Illuminate\Support\Facades\Schema::drop('users');
        $this->artisan('plane:auth-preflight')
            ->expectsOutput('Run the Plane API database migrations before checking credentials.')->assertFailed();
    }

    public function test_preflight_counts_incompatible_formats_without_printing_identity_or_hashes(): void
    {
        $this->artisan('plane:auth-preflight')->assertSuccessful();
        DB::table('users')->update(['password' => 'scrypt$16384$private-salt$8$1$digest']);
        $this->assertSame(1, \Illuminate\Support\Facades\Artisan::call('plane:auth-preflight', ['--admin-only' => true]));
        $output = \Illuminate\Support\Facades\Artisan::output();
        $this->assertStringContainsString('Unsupported scrypt', $output);
        $this->assertStringNotContainsString('private-salt', $output);
        $this->assertStringNotContainsString(self::USER, $output);
    }

    #[DataProvider('endpoints')]
    public function test_all_member_endpoints_require_service_authentication(string $action): void
    {
        $this->http('POST', '/internal/auth/member-'.$action)->assertForbidden();
        $this->bridge($action, $this->grant(), serviceToken: 'incorrect')->assertForbidden();
    }

    public static function endpoints(): array
    {
        return [['password'], ['login'], ['session'], ['logout'], ['provision-verifier'], ['change-password'], ['set-password'], ['operator-password'], ['email-issue'], ['email-consume']];
    }

    public function test_email_change_binds_the_proof_to_the_current_session_user_and_target(): void
    {
        $cookies = [self::COOKIE => $this->login()];
        $body = ['email' => 'new@example.test', 'queue_mail' => false];
        $this->bridge('email-issue', $body)->assertUnauthorized();
        $code = $this->bridge('email-issue', $body, $cookies)->assertOk()->json('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/D', $code);
        $this->bridge('email-consume', ['email' => 'other@example.test', 'code' => $code, 'queue_mail' => true], $cookies)
            ->assertBadRequest();
        $this->bridge('email-consume', ['code' => $code, 'queue_mail' => true] + $body, $cookies)->assertOk()
            ->assertJsonPath('old_email', 'admin@example.test');
        $this->bridge('session', cookies: $cookies)->assertUnauthorized();
        $this->assertDatabaseHas('users', ['id' => self::USER, 'email' => 'new@example.test', 'is_email_verified' => true]);
        $this->assertDatabaseCount('laravel_email_changes', 0);
        $this->assertDatabaseCount('laravel_mail_jobs', 2);
        $this->bridge('email-consume', ['code' => $code] + $body, $cookies)->assertUnauthorized();
    }

    public function test_email_challenges_expire_and_have_a_five_attempt_limit(): void
    {
        $cookies = [self::COOKIE => $this->login()];
        $body = ['email' => 'limit@example.test', 'queue_mail' => true];
        $this->bridge('email-issue', $body, $cookies)->assertAccepted()->assertJsonMissingPath('code');
        $this->assertDatabaseCount('laravel_mail_jobs', 1);
        for ($i = 0; $i < 5; $i++) {
            $this->bridge('email-consume', $body + ['code' => 'wrong'], $cookies)->assertBadRequest();
        }
        $this->assertDatabaseCount('laravel_email_changes', 0);
        $code = $this->bridge('email-issue', ['queue_mail' => false] + $body, $cookies)->assertOk()->json('code');
        $this->travel(11)->minutes();
        $this->bridge('email-consume', $body + ['code' => $code], $cookies)->assertBadRequest();
        $this->assertDatabaseHas('users', ['id' => self::USER, 'email' => 'admin@example.test']);
    }

    private function login(array $cookies = []): string
    {
        $response = $this->bridge('login', $this->grant(), $cookies)->assertOk()
            ->assertJsonPath('user_id', self::USER)->assertJsonPath('audience', 'member');
        $this->assertCount(1, $response->headers->getCookies());
        $cookie = $response->getCookie(self::COOKIE, false);
        $this->assertSame('/', $cookie->getPath());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertTrue($cookie->isSecure());
        return $cookie->getValue();
    }

    private function grant(): array
    {
        return ['user_id' => self::USER, 'credential_tag' => hash_hmac('sha256', "admin@example.test\0".self::passwordHash('original-password'), self::SERVICE_TOKEN)];
    }

    private function bridge(string $action, array $payload = [], array $cookies = [], string $serviceToken = self::SERVICE_TOKEN): TestResponse
    {
        $this->refreshApplication();
        return $this->call('POST', '/internal/auth/member-'.$action, [], $cookies, [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$serviceToken,
        ], json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
