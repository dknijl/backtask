<?php

namespace Tests;

use App\Auth\DjangoPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

final class PasswordRecoveryTest extends SessionTestCase
{
    private const EMAIL = 'admin@example.test';
    private const BRIDGE = 'test-only-service-token';

    public function test_transactional_reset_is_bound_to_mailbox_and_redeems_once(): void
    {
        $this->resetRequest('issue', ['email' => 'old@example.test'])->assertUnauthorized();
        $token = $this->issue();
        $row = DB::table('laravel_password_reset_tokens')->first();
        self::assertNotSame($token, $row->token_hash);
        $this->resetRequest('issue', ['email' => self::EMAIL])->assertStatus(429);
        $this->resetRequest('check', ['token' => $token])->assertNoContent();
        $data = ['token' => $token, 'password' => 'fresh Example@A6!!!'];
        $this->resetRequest('consume', $data)->assertNoContent();
        $user = DB::table('users')->first();
        self::assertTrue(DjangoPassword::matches($data['password'], $user->password));
        self::assertTrue((bool) $user->is_email_verified);
        self::assertFalse((bool) $user->is_password_autoset);
        self::assertSame(0, DB::table('laravel_password_reset_tokens')->count());
        $this->resetRequest('consume', $data)->assertUnauthorized();
        $this->resetRequest('check', ['token' => 'old-django-token'])->assertUnauthorized();
    }

    public function test_rotating_token_password_email_or_expiry_invalidates_old_link(): void
    {
        $first = $this->issue();
        $this->travel(61)->seconds();
        $second = $this->issue();
        $this->resetRequest('check', ['token' => $first])->assertUnauthorized();
        $this->resetRequest('check', ['token' => $second])->assertNoContent();
        DB::table('users')->update(['email' => 'changed@example.test']);
        $this->resetRequest('check', ['token' => $second])->assertUnauthorized();
        $third = $this->issue('changed@example.test');
        DB::table('users')->update(['password' => self::passwordHash('replacement')]);
        $this->resetRequest('check', ['token' => $third])->assertUnauthorized();
        $fourth = $this->issue('changed@example.test');
        $this->travel(3599)->seconds();
        $this->resetRequest('check', ['token' => $fourth])->assertNoContent();
        $this->travel(1)->second();
        $this->resetRequest('consume', ['token' => $fourth, 'password' => 'fresh Example@A6!!!'])->assertUnauthorized();
    }

    public function test_pending_publish_retries_the_same_link_and_stale_ack_cannot_replace_another(): void
    {
        $request = ['email' => self::EMAIL];
        $token = $this->resetRequest('issue', $request)->assertOk()->json('token');
        $this->assertSame($token, $this->resetRequest('issue', $request)->assertOk()->json('token'));
        $this->resetRequest('queued', ['token' => $token])->assertNoContent();
        $this->resetRequest('issue', $request)->assertStatus(429);
        $this->travel(61)->seconds();
        $next = $this->resetRequest('issue', $request)->assertOk()->json('token');
        $this->assertNotSame($token, $next);
        $this->resetRequest('queued', ['token' => $token])->assertNoContent();
        $this->assertSame($next, $this->resetRequest('issue', $request)->assertOk()->json('token'));
    }

    public function test_issue_and_laravel_queue_commit_together_and_retry_after_queue_failure(): void
    {
        $payload = ['email' => self::EMAIL, 'mail_site' => 'https://plane.test/spaces/'];
        DB::statement("CREATE TRIGGER blocked_queue BEFORE INSERT ON laravel_mail_jobs BEGIN SELECT RAISE(ABORT, 'queue unavailable'); END");
        $this->resetRequest('issue', $payload)->assertServerError();
        $this->assertSame(0, DB::table('laravel_password_reset_tokens')->count());
        $this->assertSame(0, DB::table('laravel_mail_deliveries')->count());
        DB::statement('DROP TRIGGER blocked_queue');
        $this->resetRequest('issue', $payload)->assertStatus(202);
        $this->resetRequest('issue', $payload)->assertStatus(429);
        $this->assertSame(1, DB::table('laravel_mail_jobs')->count());
        $this->assertSame(1, DB::table('laravel_password_reset_tokens')->count());
    }

    private function issue(string $email = self::EMAIL): string
    {
        $token = $this->resetRequest('issue', ['email' => $email])->assertOk()->json('token');
        $this->resetRequest('queued', ['token' => $token])->assertNoContent();
        return $token;
    }

    private function resetRequest(string $action, array $body): TestResponse
    {
        $this->refreshApplication();
        return $this->call('POST', '/internal/auth/member-reset-'.$action, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.self::BRIDGE,
        ], json_encode($body + ['user_id' => self::USER], JSON_THROW_ON_ERROR));
    }
}
