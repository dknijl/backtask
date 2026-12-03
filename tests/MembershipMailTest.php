<?php

namespace Tests;

use App\Mail\SendMembershipMail;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

final class MembershipMailTest extends TestCase
{
    private const INVITATION = 'c0000000-0000-0000-0000-000000000001';
    private const WORKSPACE = 'a0000000-0000-0000-0000-000000000001';
    private const ACTOR = 'b0000000-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:', 'plane_mail.use_instance_settings' => false,
            'plane_mail.defaults.EMAIL_HOST' => 'local.test', 'membership_mail.origin' => 'https://plane.test']);
        $this->artisan('migrate', ['--force' => true, '--path'=>'database/migrations'])->assertSuccessful();
        DB::statement('CREATE TABLE users (id TEXT, first_name TEXT, display_name TEXT, email TEXT, is_active BOOLEAN)');
        DB::statement('CREATE TABLE workspaces (id TEXT, name TEXT, slug TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE projects (id TEXT, workspace_id TEXT, name TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE workspace_member_invites (id TEXT, workspace_id TEXT, created_by_id TEXT, email TEXT,
            expires_at timestamp, token TEXT, message TEXT, accepted BOOLEAN, responded_at TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE project_member_invites AS SELECT *, NULL AS project_id FROM workspace_member_invites');
        DB::statement('CREATE TABLE project_members (id TEXT, workspace_id TEXT, project_id TEXT, member_id TEXT, is_active BOOLEAN, deleted_at TEXT)');
        DB::statement('CREATE TABLE workspace_members (workspace_id TEXT, member_id TEXT, is_active BOOLEAN, deleted_at TEXT)');
        DB::table('users')->insert(['id' => self::ACTOR, 'first_name' => 'Pat', 'email' => 'actor@example.test', 'is_active' => true]);
        DB::table('workspaces')->insert(['id' => self::WORKSPACE, 'name' => 'Workshop', 'slug' => 'workshop']);
        DB::table('projects')->insert(['id' => 'project', 'workspace_id' => self::WORKSPACE, 'name' => 'Project']);
    }

    private function invitation(string $kind): void
    {
        $row = ['id' => self::INVITATION, 'workspace_id' => self::WORKSPACE, 'created_by_id' => self::ACTOR,
            'email' => 'recipient@example.test', 'token' => 'invitation-secret', 'accepted' => false];
        $project = $kind === 'project_invite';
        DB::table($project ? 'project_member_invites' : 'workspace_member_invites')
            ->insert($project ? $row + ['project_id' => 'project'] : $row);
        $this->receipt($kind);
    }

    private function receipt(string $kind): void
    {
        DB::table('laravel_membership_deliveries')->insert(['id' => self::INVITATION, 'kind' => $kind,
            'object_id' => self::INVITATION, 'workspace_id' => self::WORKSPACE, 'actor_id' => self::ACTOR]);
    }

    private function publishAndWork(): ArrayTransport
    {
        $transport = new ArrayTransport();
        Mail::extend('smtp', fn () => $transport);
        $this->artisan('plane:publish-membership-mail')->assertSuccessful();
        $this->artisan('plane:publish-membership-mail')->assertSuccessful();
        $job = DB::table('laravel_mail_jobs')->sole();
        $this->assertStringNotContainsString('invitation-secret', $job->payload);
        $this->assertStringNotContainsString('@example.test', $job->payload);
        $this->artisan('queue:work', ['connection' => 'database', '--queue' => 'membership-mail', '--once' => true])->assertSuccessful();
        return $transport;
    }

    public function test_workspace_invitation_dispatches_only_once_and_keeps_proof_out_of_history(): void
    {
        $this->invitation('workspace_invite');
        $transport = $this->publishAndWork();
        (new SendMembershipMail(self::INVITATION))->handle();
        $mail = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame('recipient@example.test', $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString('/workspace-invitations/', $mail->getTextBody());
        $this->assertStringContainsString('#token=invitation-secret', $mail->getTextBody());
        $this->assertStringNotContainsString('invitation-secret', DB::table('workspace_member_invites')->value('message'));
        $this->assertDatabaseHas('laravel_membership_deliveries', ['state' => 'sent']);
    }

    public function test_project_invitation_links_the_original_project_and_secret(): void
    {
        $this->invitation('project_invite');
        $mail = $this->publishAndWork()->messages()->sole()->getOriginalMessage();
        $this->assertStringContainsString('project_id=project#token=invitation-secret', $mail->getTextBody());
        $this->assertStringContainsString('Project', $mail->getSubject());
    }

    public function test_cross_workspace_or_expired_project_invite_is_never_delivered(): void
    {
        $this->invitation('project_invite');
        DB::table('projects')->update(['workspace_id' => 'other']);
        $this->assertCount(0, $this->publishAndWork()->messages());
        $this->assertDatabaseHas('laravel_membership_deliveries', ['state' => 'obsolete']);
    }

    public function test_active_project_member_receives_addition_at_the_current_address(): void
    {
        DB::table('users')->insert(['id' => 'member', 'email' => 'member@example.test', 'is_active' => true]);
        DB::table('workspace_members')->insert(['member_id' => 'member', 'workspace_id' => self::WORKSPACE, 'is_active' => true]);
        DB::table('project_members')->insert(['id' => self::INVITATION, 'workspace_id' => self::WORKSPACE,
            'project_id' => 'project', 'member_id' => 'member', 'is_active' => true]);
        $this->receipt('project_addition');
        $mail = $this->publishAndWork()->messages()->sole()->getOriginalMessage();
        $this->assertSame('member@example.test', $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString('/workshop/projects/project/issues', $mail->getTextBody());
    }

    public function test_only_an_uncertain_receipt_accepts_a_confirmed_relay_outcome(): void
    {
        $this->invitation('workspace_invite');
        $rows = DB::table('laravel_membership_deliveries');
        $args = ['receipt' => self::INVITATION, 'outcome' => 'accepted'];
        $this->artisan('plane:membership-mail-reconcile', $args)->assertFailed();
        $rows->update(['state' => 'sending']);
        $this->artisan('plane:membership-mail-reconcile', array_merge($args, ['outcome' => 'undelivered']))->assertSuccessful();
        $this->assertSame('queued', (clone $rows)->value('state'));
        $rows->update(['state' => 'sending']);
        $this->artisan('plane:membership-mail-reconcile', $args)->assertSuccessful();
        $this->assertSame('sent', (clone $rows)->value('state'));
        $this->assertNotNull((clone $rows)->value('sent_at'));
        $this->assertStringNotContainsString('invitation-secret', DB::table('workspace_member_invites')->value('message'));
        $this->artisan('plane:membership-mail-reconcile', $args)->assertFailed();
    }
}
