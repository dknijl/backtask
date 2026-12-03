<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;

final class InboxStateTest extends TestCase
{
    private const RECEIVER = 'a0000000-0000-4000-8000-000000000001';
    private const NOTICE = 'b0000000-0000-4000-8000-000000000001';
    private const URL = '/internal/auth/inbox-state';

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:']);
        DB::statement('CREATE TABLE workspaces (id TEXT, slug TEXT, deleted_at TEXT)');
        DB::statement('CREATE TABLE users (id TEXT, is_active BOOLEAN)');
        DB::statement('CREATE TABLE workspace_members (member_id TEXT, workspace_id TEXT, is_active BOOLEAN, role INTEGER, deleted_at TEXT)');
        DB::statement('CREATE TABLE notifications (id TEXT, workspace_id TEXT, receiver_id TEXT, read_at TEXT, archived_at TEXT, updated_at TEXT, updated_by_id TEXT, deleted_at TEXT)');
        DB::table('workspaces')->insert(['id' => 'space', 'slug' => 'my-team']);
        DB::table('users')->insert(['id' => self::RECEIVER, 'is_active' => true]);
        DB::table('workspace_members')->insert(['member_id' => self::RECEIVER, 'workspace_id' => 'space', 'is_active' => true, 'role' => 5]);
        DB::table('notifications')->insert(['id' => self::NOTICE, 'receiver_id' => self::RECEIVER, 'workspace_id' => 'space']);
    }

    private function change(string $field, bool $present): array
    {
        return ['receiver_id' => self::RECEIVER, 'notification_id' => self::NOTICE, 'workspace_slug' => 'my-team',
            'field' => $field, 'present' => $present];
    }

    public function test_current_recipient_can_read_unread_archive_and_unarchive(): void
    {
        $this->postJson(self::URL, $this->change('read_at', true))->assertForbidden();
        $this->withToken(config('plane.bridge_token'));
        foreach (['read_at', 'archived_at'] as $field) {
            $this->postJson(self::URL, $this->change($field, true))->assertNoContent();
            $this->assertNotNull(DB::table('notifications')->value($field));
        }
        foreach (['read_at', 'archived_at'] as $field) {
            $this->postJson(self::URL, $this->change($field, false))->assertNoContent();
            $this->assertNull(DB::table('notifications')->value($field));
        }
        $this->assertSame(self::RECEIVER, DB::table('notifications')->value('updated_by_id'));
    }

    public function test_mismatched_workspace_recipient_and_revoked_access_do_not_mutate(): void
    {
        $this->withToken(config('plane.bridge_token'));
        $body = $this->change('archived_at', true);
        $this->postJson(self::URL, array_replace($body, ['workspace_slug' => 'other']))->assertNotFound();
        $this->postJson(self::URL, array_replace($body, ['receiver_id' => self::NOTICE]))->assertNotFound();
        $this->postJson(self::URL, array_replace($body, ['field' => 'receiver_id']))->assertUnprocessable();
        DB::table('workspace_members')->update(['is_active' => false]);
        $this->postJson(self::URL, $body)->assertNotFound();
        $this->assertNull(DB::table('notifications')->value('updated_at'));
    }
}
