<?php

namespace Tests;

use App\Mail\AuthMailQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccountNoticesTest extends SessionTestCase
{
    public function test_six_digit_change_code_submission_has_its_own_lifetime_and_encrypted_job(): void
    {
        $email = 'changed@example.test';
        $data = ['kind' => 'email-code', 'to' => $email, 'code' => '123456'];
        $this->postJson('/internal/auth/mail', $data)->assertForbidden();
        $this->withToken(config('plane.bridge_token'))->postJson('/internal/auth/mail', $data)->assertAccepted();
        $this->postJson('/internal/auth/mail', $data)->assertAccepted();
        $this->postJson('/internal/auth/mail', array_merge($data, ['code' => '12345678']))->assertUnprocessable();
        $this->assertDatabaseCount('laravel_mail_deliveries', 1);
        $this->assertStringNotContainsString($email, DB::table('laravel_mail_jobs')->sole()->payload);
        $this->assertEqualsWithDelta(now()->addMinutes(10)->timestamp, strtotime(DB::table('laravel_mail_deliveries')->sole()->expires_at), 2);
    }

    public function test_publication_is_retryable_and_does_not_lose_account_notices(): void
    {
        $id = (string) Str::uuid();
        $row = ['id' => $id, 'kind' => 'activated', 'recipient' => 'first@example.test', 'site' => 'https://plane.test'];
        DB::table('laravel_account_notices')->insert($row);
        DB::statement("CREATE TRIGGER reject_queue BEFORE INSERT ON laravel_mail_jobs BEGIN SELECT RAISE(ABORT, 'queue unavailable'); END");
        try {
            $this->artisan('plane:publish-account-notices')->run();
            $this->fail('The unavailable queue should stop publication.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('laravel_account_notices', ['id' => $id]);
            $this->assertDatabaseCount('laravel_mail_deliveries', 0);
            $this->assertDatabaseCount('laravel_mail_jobs', 0);
        }
        DB::statement('DROP TRIGGER reject_queue');
        $this->artisan('plane:publish-account-notices')->assertSuccessful();
        $this->assertDatabaseCount('laravel_account_notices', 0);
        DB::table('laravel_account_notices')->insert($row);
        $this->artisan('plane:publish-account-notices')->assertSuccessful();
        $this->assertDatabaseCount('laravel_mail_deliveries', 1);
        $this->assertDatabaseCount('laravel_mail_jobs', 1);
        $this->assertNull(DB::table('laravel_mail_deliveries')->sole()->expires_at);
        $this->travel(3)->days();
        AuthMailQueue::enqueue(['kind' => 'email-changed', 'to' => 'another@example.test', 'event' => (string) Str::uuid()]);
        $this->assertDatabaseCount('laravel_mail_deliveries', 2);
        $receipt = DB::table('laravel_mail_deliveries')->orderBy('id')->first();
        DB::table('laravel_mail_deliveries')->where('id', $receipt->id)->update(['state' => 'sending']);
        $this->artisan('plane:auth-mail-reconcile', ['receipt' => $receipt->id, 'outcome' => 'accepted'])->assertSuccessful();
        $this->assertNotNull(DB::table('laravel_mail_deliveries')->where('id', $receipt->id)->value('expires_at'));
    }
}
