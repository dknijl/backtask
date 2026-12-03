<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ExternalProjectsTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    private function key(string $actor, string $workspace): string
    {
        $key = 'team_'.bin2hex(random_bytes(20));
        DB::table('api_tokens')->insert(['id' => (string) Str::uuid(), 'user_id' => $actor, 'workspace_id' => $workspace,
            'is_active' => true, 'user_type' => 0, 'label' => 'local', 'description' => '', 'token' => $key,
            'created_at' => now(), 'updated_at' => now()]);
        return $key;
    }

    private function api(string $key, string $method, string $path, array $body = [])
    {
        $this->app?->flush();
        gc_collect_cycles();
        $this->refreshApplication();
        return $this->call($method, '/api/v1/'.$path, $body, [], [], ['HTTP_X_API_KEY' => $key, 'HTTP_ACCEPT' => 'application/json']);
    }

    public function test_tokens_discover_projects_and_manage_only_their_team_through_published_methods(): void
    {
        $owner = $this->actor('owner@example.test');
        $member = $this->actor('member@example.test');
        $guest = $this->actor('guest@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Team', 'slug' => 'team'])->json('id');
        $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Other', 'slug' => 'other'])->json('id');
        Workspaces::addMember($workspace, $member[0], 15, $owner[0]);
        Workspaces::addMember($workspace, $guest[0], 5, $owner[0]);
        $w = 'workspaces/team/';
        $key = $this->key($owner[0], $workspace);
        $mk = $this->key($member[0], $workspace);
        $gk = $this->key($guest[0], $workspace);
        $this->api($key, 'GET', 'users/me/')->assertOk()->assertJsonPath('email', 'owner@example.test')->assertJsonMissingPath('password');
        $this->api($key, 'GET', 'workspaces/other/projects/')->assertForbidden();
        $this->api($key, 'GET', $w)->assertOk()->assertJsonStructure(['invitations']);
        $this->api($gk, 'GET', $w.'members/')->assertForbidden();
        $this->api($key, 'GET', $w.'members-lite/?per_page=1')->assertOk()->assertJsonPath('total_count', 3)->assertJsonCount(1, 'results');
        $this->api($gk, 'POST', $w.'projects/', ['name' => 'Denied', 'identifier' => 'NO'])->assertForbidden();
        $project = $this->api($key, 'POST', $w.'projects/', ['name' => 'Private', 'identifier' => 'priv', 'network' => 0])
            ->assertCreated()->assertJsonPath('identifier', 'PRIV')->assertJsonPath('workspace', $workspace)->json('id');
        $this->assertDatabaseCount('states', 6);
        $base = $w.'projects/'.$project.'/';
        $this->api($key, 'GET', $w.'projects/?fields=id,name')->assertJsonPath('results.0.name', 'Private')->assertJsonMissingPath('results.0.identifier');
        $this->api($mk, 'GET', $w.'projects-lite/')->assertJsonCount(0, 'results');
        $this->api($mk, 'GET', $base)->assertNotFound();
        $this->api($key, 'PATCH', $base, ['identifier' => 'team', 'intake_view' => true, 'external_id' => '42'])
            ->assertOk()->assertJsonPath('intake_view', true)->assertJsonPath('identifier', 'TEAM');
        $this->assertDatabaseHas('project_identifiers', ['project_id' => $project, 'name' => 'TEAM']);
        $this->assertDatabaseHas('intakes', ['project_id' => $project, 'is_default' => true]);
        $this->api($key, 'GET', $base.'summary/?fields=states,members')->assertJsonPath('counts.states', 5)->assertJsonPath('counts.members', 1);
        $row = $this->api($key, 'POST', $base.'members/', ['member' => $member[0], 'role' => 15])->assertCreated()->assertJsonPath('member', $member[0])->json('id');
        $this->api($mk, 'GET', $base.'project-members-lite/')->assertJsonPath('total_count', 2);
        $this->api($mk, 'PATCH', $base, ['name' => 'Denied'])->assertForbidden();
        $this->api($key, 'PATCH', $base.'project-members/'.$row.'/', ['role' => 5])->assertOk()->assertJsonPath('role', 5);
        $this->api($mk, 'GET', $base.'members/')->assertOk()->assertDontSee('owner@example.test');
        $this->api($key, 'POST', $base.'archive/')->assertNoContent();
        $this->api($key, 'GET', $w.'projects-lite/')->assertJsonCount(0, 'results');
        $this->api($key, 'GET', $w.'projects-lite/?include_archived=true')->assertJsonPath('results.0.id', $project);
        $this->api($key, 'GET', $base.'work-items/')->assertForbidden();
        $this->api($key, 'PATCH', $base, ['name' => 'Archived'])->assertBadRequest();
        $this->api($key, 'DELETE', $base.'archive/')->assertNoContent();
        $this->api($key, 'DELETE', $base.'members/'.$row.'/')->assertNoContent();
        $this->api($mk, 'GET', $base.'work-items/')->assertForbidden();
        $this->api($key, 'GET', $base.'project-members-lite/')->assertOk()
            ->assertJsonFragment(['id' => $member[0], 'is_active' => false]);
        $this->api($key, 'DELETE', $base)->assertNoContent();
        $this->api($key, 'GET', $base)->assertNotFound();
        $this->api($key, 'GET', $w.'projects/')->assertJsonCount(0, 'results');
        $this->api($key, 'POST', $w.'projects/', ['name' => 'Private', 'identifier' => 'TEAM'])->assertCreated();
        $invite = $this->api($key, 'POST', $w.'invitations/', ['email' => 'next@example.test', 'role' => 15])->assertCreated()->json('id');
        $this->api($key, 'GET', $w.'invitations/'.$invite.'.json')->assertOk()->assertJsonMissingPath('invite_url')->assertJsonMissingPath('token');
        $this->api($key, 'POST', $w.'invitations/', ['email' => 'next@example.test'])->assertBadRequest();
        $this->api($key, 'PATCH', $w.'invitations/'.$invite.'/', ['email' => 'else@example.test'])->assertBadRequest();
        $this->api($key, 'PUT', $w.'invitations/'.$invite.'/', ['email' => 'next@example.test', 'role' => 20])->assertOk()->assertJsonPath('role', 20);
        $this->api($key, 'GET', $w.'invitations.json')->assertOk()->assertJsonPath('0.id', $invite)->assertJsonMissingPath('0.token');
        $this->api($key, 'PATCH', $w.'invitations/'.$invite.'/', ['role' => 5])->assertOk()->assertJsonPath('role', 5);
        $this->api($mk, 'DELETE', $w.'invitations/'.$invite.'/')->assertForbidden();
        $this->api($key, 'DELETE', $w.'invitations/'.$invite.'/')->assertNoContent();
        DB::table('workspace_members')->where('workspace_id', $workspace)->where('member_id', $owner[0])->update(['is_active' => false]);
        $this->api($key, 'GET', $w.'projects/')->assertForbidden();
    }

    public function test_personal_token_and_scoped_tokens_discover_the_same_authorized_project_and_reject_foreign_values(): void
    {
        $owner = $this->actor('owner@example.test');
        $collaborator = $this->actor('member@example.test');
        $outside = $this->actor('outside@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Local', 'slug' => 'local'])->assertCreated()->json('id');
        $other = $this->requestAs($outside, 'POST', '/api/workspaces/', ['name' => 'Side', 'slug' => 'side'])->assertCreated()->json('id');
        Workspaces::addMember($workspace, $collaborator[0], 15, $owner[0]);
        $tokenPath = '/api/users/api-tokens/';
        $credential = $this->requestAs($owner, 'POST', $tokenPath, ['label' => 'Integration'])->assertCreated()->json();
        $key = $credential['token'];
        $collaboratorKey = $this->key($collaborator[0], $workspace);
        $outsideKey = $this->key($outside[0], $other);
        $root = 'workspaces/local/projects/';
        $foreign = $this->api($outsideKey, 'POST', 'workspaces/side/projects/', ['name' => 'Other', 'identifier' => 'SIDE'])->assertCreated()->json('id');
        $foreignState = DB::table('states')->where('project_id', $foreign)->value('id');
        $id = $this->api($key, 'POST', $root, ['name' => 'Visible', 'identifier' => 'pub', 'network' => 2,
            'timezone' => 'America/New_York', 'project_lead' => $owner[0], 'intake_view' => true, 'icon_prop' => ['name' => 'home']])
            ->assertCreated()->assertJsonPath('icon_prop.name', 'home')->json('id');
        $item = $root.$id.'/';
        $this->api($key, 'GET', $root.'?fields=id,project_lead,workspace&expand=workspace,project_lead')
            ->assertOk()->assertJsonPath('results.0.workspace.slug', 'local')->assertJsonPath('results.0.project_lead.email', 'owner@example.test')
            ->assertJsonMissingPath('results.0.name');
        $this->api($collaboratorKey, 'GET', $item)->assertOk()->assertJsonPath('is_member', false);
        $this->api($collaboratorKey, 'GET', $item.'summary/')->assertNotFound();
        $this->api($collaboratorKey, 'POST', $item.'archive/')->assertForbidden();
        $this->api($key, 'GET', 'workspaces/side/projects/')->assertForbidden();
        foreach (['project_lead' => $outside[0], 'default_assignee' => $outside[0], 'default_state' => $foreignState] as $field => $value) {
            $this->api($key, 'PATCH', $item, [$field => $value])->assertBadRequest()->assertJsonStructure([$field]);
        }
        $this->api($key, 'POST', $item.'members/', ['member' => $outside[0], 'role' => 15])->assertBadRequest();
        $this->api($key, 'GET', $root.$foreign.'/')->assertNotFound();
        $this->api($key, 'DELETE', $root.$foreign.'/')->assertForbidden();
        $this->api($outsideKey, 'GET', 'workspaces/side/projects/'.$foreign.'/')->assertOk();
        $state = DB::table('states')->where('project_id', $id)->where('group', 'backlog')->value('id');
        $this->api($key, 'PATCH', $item, ['default_state' => $state])->assertOk()->assertJsonPath('default_state', $state);
        $issue = $this->api($key, 'POST', $item.'work-items/', ['name' => 'Triage'])->assertCreated()->json('id');
        $intake = DB::table('intakes')->where('project_id', $id)->value('id');
        $snooze = (string) Str::uuid();
        DB::table('intake_issues')->insert(['id' => $snooze, 'workspace_id' => $workspace, 'project_id' => $id, 'intake_id' => $intake, 'issue_id' => $issue,
            'extra' => '{}', 'status' => 0, 'snoozed_till' => '2026-07-14 04:00:00+00:00', 'created_at' => now(), 'updated_at' => now()]);
        $hook = (string) Str::uuid();
        DB::table('webhooks')->insert(['workspace_id' => $workspace, 'id' => $hook, 'project' => true,
            'url' => 'https://receiver.invalid/', 'secret_key' => 'test', 'issue' => false, 'module' => false, 'cycle' => false,
            'issue_comment' => false, 'is_active' => true, 'is_internal' => false, 'version' => 'v1', 'created_at' => now(), 'updated_at' => now()]);
        $this->api($key, 'PATCH', $item, ['timezone' => 'Asia/Tokyo'])->assertOk();
        $events = DB::table('laravel_domain_webhook_deliveries')->where('webhook_id', $hook);
        $event = json_decode((clone $events)->value('payload'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$id, 'timezone', 'America/New_York', 'Asia/Tokyo'],
            [$event['data']['id'], $event['activity']['field'], $event['activity']['old_value'], $event['activity']['new_value']]);
        $this->api($key, 'PATCH', $item, ['timezone' => 'Asia/Tokyo'])->assertOk();
        self::assertSame(1, (clone $events)->count());
        $time = new \DateTimeImmutable(DB::table('intake_issues')->where('id', $snooze)->value('snoozed_till'));
        self::assertSame('2026-07-13 15:00', $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i'));
        $this->api($key, 'GET', $item.'summary/')->assertOk()->assertJsonPath('counts.intakes', 1)->assertJsonPath('counts.issues', 1);
        $this->api($key, 'DELETE', $item)->assertNoContent();
        self::assertSame(2, (clone $events)->count());
        foreach (['intake_issues', 'issues', 'intakes', 'states', 'project_members', 'project_identifiers'] as $table) {
            self::assertFalse(DB::table($table)->where('workspace_id', $workspace)->where('project_id', $id)->whereNull('deleted_at')->exists(), $table);
        }
        self::assertSame(6, DB::table('states')->where('workspace_id', $other)->where('project_id', $foreign)->whereNull('deleted_at')->count());
        $this->requestAs($owner, 'DELETE', $tokenPath.$credential['id'].'/')->assertNoContent();
        $this->api($key, 'GET', $root)->assertForbidden();
    }
}
