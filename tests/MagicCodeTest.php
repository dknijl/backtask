<?php

namespace Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

final class MagicCodeTest extends SessionTestCase
{
    private function magic(string $action, array $data = []): TestResponse
    {
        $email = $data['email'] ?? 'member@example.test';
        $epoch = $data['epoch'] ?? hash('sha256', 'initial');
        $service = app(\App\Http\MagicCodeController::class);
        $result = $action === 'issue' ? $service->issueFor($email,$epoch) : $service->consumeFor($email,$epoch,$data['code']);
        return TestResponse::fromBaseResponse($result);
    }

    private function issue(): string
    {
        $this->magic('issue')->assertNoContent(202);
        $code = $this->lastQueuedAuthMail()['code'];
        $this->assertMatchesRegularExpression('/^[1-9][0-9]{7}$/D', $code);
        return $code;
    }

    public function test_reissue_and_verify_budgets_are_independent_and_deadlines_do_not_slide(): void
    {
        $this->freezeSecond();
        $this->issue();
        $this->travel(300)->seconds();
        $this->issue();
        $this->issue();
        $last = $this->issue();
        $this->magic('issue')->assertTooManyRequests();
        for ($i = 0; $i < 4; ++$i) {
            $this->magic('consume', ['code' => '00000000'])->assertUnauthorized();
        }
        $this->magic('consume', ['code' => '00000000'])->assertTooManyRequests();
        $this->magic('consume', ['code' => $last])->assertGone();
        $this->travel(299)->seconds();
        $this->magic('issue')->assertTooManyRequests();
        $this->travel(1)->second();
        $code = $this->issue();
        $this->travel(599)->seconds();
        $this->magic('consume', ['code' => '00000000'])->assertUnauthorized();
        $this->travel(1)->second();
        $this->magic('consume', ['code' => $code])->assertGone();
    }

    public function test_mail_issuance_saves_only_a_hash_and_consumption_is_scoped(): void
    {
        $code = $this->issue();
        $this->assertDatabaseCount('laravel_mail_jobs', 1);
        $row = DB::table('laravel_magic_challenges')->sole();
        $this->assertNotSame($code, $row->code_hash);
        $this->assertSame(1, $row->issued);
        $this->magic('consume', ['code' => $code, 'epoch' => hash('sha256', 'next')])->assertGone();
        $this->magic('consume', ['code' => $code, 'email' => 'different@example.test'])->assertGone();
        $this->magic('consume', ['code' => $code])->assertNoContent();
        $this->magic('consume', ['code' => $code])->assertGone();
    }

    public function test_queue_and_challenge_rollback_together(): void
    {
        DB::statement("CREATE TRIGGER block_queue BEFORE INSERT ON laravel_mail_jobs BEGIN SELECT RAISE(ABORT, 'queue unavailable'); END");
        try {
            $this->magic('issue');
            self::fail('A failed queue write must fail issuance.');
        } catch (\Illuminate\Database\QueryException $error) {
            self::assertStringContainsString('queue unavailable',$error->getMessage());
        }
        $this->assertDatabaseCount('laravel_magic_challenges', 0);
        $this->assertDatabaseCount('laravel_mail_jobs', 0);
        $this->assertDatabaseCount('laravel_mail_deliveries', 0);
        DB::statement('DROP TRIGGER block_queue');
        $this->magic('issue')->assertNoContent(202);
        $this->assertDatabaseCount('laravel_magic_challenges', 1);
        $this->assertDatabaseCount('laravel_mail_jobs', 1);
        $this->assertDatabaseCount('laravel_mail_deliveries', 1);
    }

    public function test_two_concurrent_requests_can_only_redeem_once(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('Concurrent verification needs the pcntl extension.');
        }
        $code = $this->issue();
        DB::disconnect();
        $children = [];
        for ($i = 0; $i < 2; ++$i) {
            [$gate, $worker] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $pid = pcntl_fork();
            if ($pid === 0) {
                fclose($gate);
                fread($worker, 1);
                $status = $this->magic('consume', ['code' => $code])->getStatusCode();
                exit(match ($status) { 204 => 0, 410 => 1, default => 2 });
            }
            $this->assertGreaterThan(0, $pid);
            fclose($worker);
            $children[$pid] = $gate;
        }
        foreach ($children as $gate) {
            fwrite($gate, '1');
            fclose($gate);
        }
        $outcomes = [];
        foreach (array_keys($children) as $pid) {
            pcntl_waitpid($pid, $status);
            $outcomes[] = pcntl_wexitstatus($status);
        }
        sort($outcomes);
        $this->assertSame([0, 1], $outcomes);
    }
}
