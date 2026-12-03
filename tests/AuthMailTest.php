<?php

namespace Tests;

use App\Mail\PlaneSmtp;
use App\Mail\AuthMailQueue;
use App\Mail\SendAuthMail;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthMailTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:']);
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }

    public function test_private_submission_queues_one_encrypted_job_for_the_same_challenge(): void
    {
        $payload = ['kind' => 'magic', 'to' => 'member@example.test', 'code' => '12345678'];
        $path = '/internal/auth/mail';
        $this->postJson($path, $payload)->assertForbidden();
        $this->withToken(config('plane.bridge_token'))->postJson($path, $payload)->assertAccepted();
        $this->postJson($path, $payload)->assertAccepted();
        AuthMailQueue::enqueue(array_reverse($payload, true));
        $this->assertDatabaseCount('laravel_mail_jobs', 1);
        $job = DB::table('laravel_mail_jobs')->sole();
        $this->assertSame('auth-mail', $job->queue);
        $this->assertStringNotContainsString('member@example.test', $job->payload);
        $this->assertStringNotContainsString('12345678', $job->payload);
        $this->assertDatabaseCount('laravel_mail_deliveries', 1);
    }

    public function test_invalid_challenges_do_not_enqueue_mail(): void
    {
        $this->withToken(config('plane.bridge_token'))->postJson('/internal/auth/mail',
            ['kind' => 'magic', 'to' => 'member@example.test', 'code' => 'abc'])->assertUnprocessable();
        $this->assertDatabaseCount('laravel_mail_jobs', 0);
    }

    public function test_worker_reads_current_database_settings_with_environment_fallback(): void
    {
        Schema::create('instance_configurations', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value');
            $table->boolean('is_encrypted')->default(false);
            $table->softDeletes();
        });
        config(['plane_mail.use_instance_settings' => true, 'plane_mail.defaults.EMAIL_HOST' => 'env.test',
            'plane_mail.django_key' => 'fixture']);
        DB::table('instance_configurations')->insert([
            ['key' => 'EMAIL_HOST', 'value' => 'relay.test'],
            ['key' => 'EMAIL_USE_TLS', 'value' => '1'],
        ]);
        DB::table('instance_configurations')->insert(['key' => 'EMAIL_HOST_PASSWORD', 'is_encrypted' => true,
            'value' => 'gAAAAABrEBr8chWke-k6cUcySW3k1Xqzy8qVE_rwhQfq39r1c7bFJLoydsIvmhEkZpxEunhvEhuV0mKs6JeJVN66JzYPwNr3oFr18kcDsMsGB7WUiV6Ai5E=']);
        $this->assertSame('private test relay', PlaneSmtp::configuration()['password']);
        $this->assertSame('relay.test', PlaneSmtp::configuration()['host']);
        $this->assertTrue(PlaneSmtp::configuration()['require_tls']);
        config(['plane_mail.use_instance_settings' => false]);
        $this->assertSame('env.test', PlaneSmtp::configuration()['host']);
    }

    public static function smtpFailures(): array
    {
        return [['start', 0, 'queued'], ['send', 450, 'queued'], ['send', 0, 'sending']];
    }

    #[DataProvider('smtpFailures')]
    public function test_worker_and_operator_recovery(string $stage, int $code, string $expected): void
    {
        config(['plane_mail.use_instance_settings' => false, 'plane_mail.defaults.EMAIL_HOST' => 'relay.test']);
        $data = ['kind' => 'magic', 'to' => 'fixture@example.test', 'code' => '23456789'];
        AuthMailQueue::enqueue($data);
        $id = DB::table('laravel_mail_deliveries')->sole()->id;
        $transport = $this->createMock(SmtpTransport::class);
        $transport->expects($this->once())->method($stage)->willThrowException(new TransportException('relay details', $code));
        Mail::extend('smtp', fn () => $transport);
        $job = (new SendAuthMail($id, $data))->withFakeQueueInteractions();
        try {
            $job->handle();
            $this->assertSame('sending', $expected);
            $job->assertFailed();
        } catch (\RuntimeException $e) {
            $this->assertSame('queued', $expected);
            $this->assertStringNotContainsString('relay details', $e->getMessage());
        }
        $this->assertDatabaseHas('laravel_mail_deliveries', ['id' => $id, 'state' => $expected]);
        if ($expected === 'sending') {
            // A recovered worker must hold this message until the relay confirms the outcome.
            $job->handle();
            $job->assertFailed();
            $this->artisan('plane:auth-mail-reconcile', ['receipt' => $id, 'outcome' => 'accepted'])->assertSuccessful();
            $this->artisan('plane:auth-mail-reconcile', ['receipt' => $id, 'outcome' => 'undelivered'])->assertFailed();
            $this->assertDatabaseHas('laravel_mail_deliveries', ['id' => $id, 'state' => 'sent']);
        }
    }
}
