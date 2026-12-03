<?php

namespace Tests;

use App\Mail\IssueDigest;
use App\Mail\SendIssueDigest;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

final class IssueDigestTest extends SessionTestCase
{
    private const ACTOR = '6803ca8d-326c-46b6-8e42-af72c60b067d';
    private string $workspace;
    private string $project;
    private string $issue;

    public function test_retention_configuration_respects_zero_and_rejects_invalid_windows(): void
    {
        $key = 'EMAIL_LOG_RETENTION_DAYS';
        $original = $_ENV[$key] ?? null;
        try {
            foreach (['28' => 28, '0' => 0, '-3' => 7, 'invalid' => 7] as $input => $expected) {
                $_ENV[$key] = (string) $input;
                $settings = require config_path('plane.php');
                $this->assertSame($expected, $settings['digest_retention_days']);
            }
        } finally {
            if ($original === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $original;
            }
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['membership_mail.origin' => 'https://plane.test',
            'plane_mail.use_instance_settings' => false, 'plane_mail.defaults.EMAIL_HOST' => 'relay.test']);
        Schema::table('users', function (Blueprint $t) {
            foreach (['first_name', 'last_name', 'display_name'] as $column) {
                $t->string($column)->default('');
            }
        });
        DB::table('users')->insert(['id' => self::ACTOR, 'email' => 'actor@example.test', 'password' => '!', 'display_name' => 'Actor']);
        foreach ([
            'workspaces' => 'id text primary key, slug text, deleted_at text',
            'projects' => 'id text primary key, workspace_id text, identifier text, guest_view_all_features boolean default false, archived_at text, deleted_at text',
            'issues' => 'id text primary key, project_id text, workspace_id text, sequence_id integer, name text, created_by_id text, is_draft boolean default false, archived_at text, deleted_at text',
            'project_members' => 'workspace_id text, project_id text, member_id text, role integer, is_active boolean default true, deleted_at text',
            'workspace_members' => 'workspace_id text, member_id text, role integer default 15, is_active boolean default true, deleted_at text',
            'plane_digest_preferences' => 'user_id text, minutes integer',
            'backtask_workspace_modes' => 'workspace_id text, enabled boolean',
            'backtask_workspace_policies' => 'workspace_id text, digest_enabled boolean',
            'user_notification_preferences' => 'workspace_id text,project_id text,user_id text, mention boolean default true, state_change boolean default true, property_change boolean default false, comment boolean default false, issue_completed boolean default true, deleted_at text',
            'states' => 'id text, project_id text, "group" text, deleted_at text',
            'email_notification_logs' => 'id text primary key, receiver_id text, triggered_by_id text, entity_identifier text, entity_name text, data text, created_at timestamp, processed_at timestamp, sent_at timestamp, deleted_at timestamp',
        ] as $table => $columns) {
            DB::statement("CREATE TABLE $table ($columns)");
        }
        $this->workspace = (string) Str::uuid();
        $this->project = (string) Str::uuid();
        $this->issue = (string) Str::uuid();
        DB::table('workspaces')->insert(['id' => $this->workspace, 'slug' => 'hello']);
        DB::table('projects')->insert(['id' => $this->project, 'workspace_id' => $this->workspace, 'identifier' => 'PROJ']);
        $this->addIssue($this->issue);
        foreach ([self::USER, self::ACTOR] as $user) {
            DB::table('workspace_members')->insert(['member_id' => $user, 'workspace_id' => $this->workspace]);
            DB::table('project_members')->insert(['member_id' => $user, 'workspace_id' => $this->workspace, 'project_id' => $this->project, 'role' => 15]);
            DB::table('user_notification_preferences')->insert(['user_id' => $user]);
        }
    }

    private function addIssue(string $id): void
    {
        DB::table('issues')->insert(['id' => $id, 'project_id' => $this->project, 'workspace_id' => $this->workspace,
            'sequence_id' => 12, 'name' => "Title\r\nHeader", 'created_by_id' => self::ACTOR]);
    }

    private function log(string $field, array $row = [], array $activity = []): string
    {
        $id = (string) Str::uuid();
        DB::table('email_notification_logs')->insert($row + ['id' => $id, 'receiver_id' => self::USER,
            'triggered_by_id' => self::ACTOR, 'entity_identifier' => $this->issue, 'entity_name' => 'issue', 'created_at' => now(),
            'data' => json_encode(['issue_activity' => $activity + ['field' => $field, 'old_value' => 'Before', 'new_value' => 'After']])]);
        return $id;
    }

    private function publish(): void
    {
        $this->artisan('plane:publish-issue-digests')->assertSuccessful();
    }

    public function test_groups_pending_cutoff_by_recipient_and_issue_and_keeps_previously_claimed_rows(): void
    {
        $other = (string) Str::uuid();
        $this->addIssue($other);
        $first = $this->log('state');
        $second = $this->log('comment');
        $this->log('state', ['entity_identifier' => $other]);
        $this->log('state', ['receiver_id' => self::ACTOR]);
        $future = $this->log('state', ['created_at' => now()->addMinute()]);
        $claimed = $this->log('state', ['processed_at' => now()->subMinutes(3)]);
        $this->publish();
        $this->publish();
        $this->assertDatabaseCount('laravel_digest_deliveries', 3);
        $this->assertDatabaseCount('laravel_mail_jobs', 3);
        $this->assertDatabaseMissing('laravel_digest_items', ['log_id' => $future]);
        $this->assertDatabaseMissing('laravel_digest_items', ['log_id' => $claimed]);
        $group = DB::table('laravel_digest_deliveries')->where('receiver_id', self::USER)->where('issue_id', $this->issue)->sole();
        $this->assertEqualsCanonicalizing([$first, $second], DB::table('laravel_digest_items')->where('digest_id', $group->id)->pluck('log_id')->all());
        $this->travel(5)->minutes();
        $this->publish();
        $this->assertDatabaseHas('laravel_digest_items', ['log_id' => $future]);
    }

    public function test_current_receiver_policy_and_log_context_filter_content_and_confirmation(): void
    {
        $selected = $this->log('state');
        $mention = $this->log('mention', [], ['new_value' => '<p>hello <mention-component entity_identifier="'.self::ACTOR.'"></mention-component></p>']);
        $hidden = $this->log('comment', [], ['new_value' => 'private disabled comment']);
        $this->log('state', ['data' => json_encode(['issue' => ['project_id' => 'wrong'], 'issue_activity' => ['field' => 'state', 'new_value' => 'foreign']])]);
        $this->publish();
        $receipt = DB::table('laravel_digest_deliveries')->sole();
        $message = IssueDigest::message($receipt);
        $this->assertEqualsCanonicalizing([$selected, $mention], $message['ids']);
        $this->assertSame('PROJ-12 TitleHeader', $message['subject']);
        $this->assertStringContainsString('hello @Actor', $message['text']);
        $this->assertStringContainsString('https://plane.test/hello/projects/'.$this->project.'/issues/'.$this->issue, $message['text']);
        $this->assertStringNotContainsString('private disabled comment', $message['html']);
        $this->assertStringNotContainsString('foreign', $message['text']);
        DB::table('workspace_members')->where('member_id', self::USER)->update(['role'=>5]);
        $this->assertNull(IssueDigest::message($receipt));
        DB::table('workspace_members')->where('member_id', self::USER)->update(['role'=>15]);
        DB::table('project_members')->where('member_id', self::USER)->update(['role' => 5]);
        $this->assertNull(IssueDigest::message($receipt));
        DB::table('issues')->update(['created_by_id' => self::USER]);
        $this->assertNotNull(IssueDigest::message($receipt));
        DB::table('workspace_members')->where('member_id', self::USER)->update(['is_active' => false]);
        (new SendIssueDigest($receipt->id))->handle();
        $this->assertDatabaseHas('laravel_digest_deliveries', ['id' => $receipt->id, 'state' => 'obsolete']);
        $this->assertDatabaseHas('email_notification_logs', ['id' => $hidden, 'sent_at' => null]);
    }

    public function test_worker_holds_uncertain_smtp_outcome_and_reconciliation_marks_only_included_logs(): void
    {
        $included = $this->log('state');
        $skipped = $this->log('comment');
        $this->publish();
        $receipt = DB::table('laravel_digest_deliveries')->sole();
        $transport = $this->createMock(SmtpTransport::class);
        $transport->expects($this->once())->method('send')->willThrowException(new TransportException('lost reply'));
        Mail::extend('smtp', fn () => $transport);
        $job = (new SendIssueDigest($receipt->id))->withFakeQueueInteractions();
        $job->handle();
        $job->assertFailed();
        $job->handle();
        $this->assertDatabaseHas('laravel_digest_deliveries', ['id' => $receipt->id, 'state' => 'sending']);
        $this->artisan('plane:digest-mail-reconcile', ['receipt' => $receipt->id, 'outcome' => 'accepted'])->assertSuccessful();
        $this->assertDatabaseHas('laravel_digest_deliveries', ['id' => $receipt->id, 'state' => 'sent']);
        $this->assertNotNull(DB::table('email_notification_logs')->where('id', $included)->value('sent_at'));
        $this->assertNull(DB::table('email_notification_logs')->where('id', $skipped)->value('sent_at'));
    }

    public function test_completed_state_preference_and_property_fallback_use_project_scoped_state(): void
    {
        DB::table('user_notification_preferences')->where('user_id', self::USER)->update(['state_change' => false]);
        $completed = (string) Str::uuid();
        $foreign = (string) Str::uuid();
        DB::table('states')->insert([
            ['id' => $completed, 'project_id' => $this->project, 'group' => 'completed'],
            ['id' => $foreign, 'project_id' => (string) Str::uuid(), 'group' => 'completed'],
        ]);
        $included = $this->log('state', [], ['new_identifier' => $completed]);
        $this->log('state', [], ['new_identifier' => $foreign]);
        $this->log('comment');
        $this->log('description');
        $this->publish();
        $receipt = DB::table('laravel_digest_deliveries')->sole();
        $this->assertSame([$included], IssueDigest::message($receipt)['ids']);
        DB::table('user_notification_preferences')->where('user_id', self::USER)->update(['property_change' => true]);
        $this->assertCount(3, IssueDigest::message($receipt)['ids']);
    }

    public function test_explicit_smtp_decline_remains_retryable(): void
    {
        $this->log('state');
        $this->publish();
        $receipt = DB::table('laravel_digest_deliveries')->sole();
        $transport = $this->createMock(SmtpTransport::class);
        $transport->expects($this->once())->method('send')->willThrowException(new TransportException('declined', 450));
        Mail::extend('smtp', fn () => $transport);
        try {
            (new SendIssueDigest($receipt->id))->handle();
            $this->fail('A transient rejection should release the digest for retry.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('SMTP relay declined', $error->getMessage());
        }
        $this->assertDatabaseHas('laravel_digest_deliveries', ['id' => $receipt->id, 'state' => 'queued']);
        $this->assertNull(DB::table('email_notification_logs')->sole()->sent_at);
    }

    public function test_queue_failure_rolls_back_claim(): void
    {
        $id = $this->log('state');
        DB::statement("CREATE TRIGGER reject_queue BEFORE INSERT ON laravel_mail_jobs BEGIN SELECT RAISE(ABORT, 'queue unavailable'); END");
        try {
            $this->artisan('plane:publish-issue-digests')->run();
            $this->fail('The unavailable queue should stop publication.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('email_notification_logs', ['id' => $id, 'processed_at' => null]);
            $this->assertDatabaseCount('laravel_digest_deliveries', 0);
        }
        DB::statement('DROP TRIGGER reject_queue');
        $this->publish();
        $this->assertDatabaseCount('laravel_mail_jobs', 1);
    }
}
