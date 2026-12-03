<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class WorkspaceProjectsTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_only_workspace_admins_can_change_the_restored_workspace_logo(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        $slug = 'rewrite-fixture';
        $url = '/api/workspaces/'.$slug.'/';
        $workspace = DB::table('workspaces')->where('slug', $slug);
        $workspace->update(['logo' => 'https://example.test/logo.png']);
        DB::table('users')->where('email', 'guest@example.test')->update(['password' => \App\Auth\DjangoPassword::encode('synthetic-fixture-password')]);
        [$cookies, $csrf] = $this->loginFixtureAccount('guest@example.test');
        $this->call('GET', $url, [], $cookies)->assertOk()->assertJsonPath('logo', 'https://example.test/logo.png');
        $this->call('PATCH', $url, ['logo' => '', 'csrfmiddlewaretoken' => $csrf], $cookies)->assertForbidden();
        [$cookies, $csrf] = $this->loginFixtureAccount('owner@example.test');
        $this->call('PATCH', $url, ['logo' => '', 'csrfmiddlewaretoken' => $csrf], $cookies)->assertOk()->assertJsonPath('logo', null);
        self::assertNull($workspace->value('logo'));
        $this->call('PATCH', $url, ['role' => 20, 'csrfmiddlewaretoken' => $csrf], $cookies)->assertStatus(400);
    }

    use InteractsWithProjectMembers;

    public function test_published_comments_only_expose_the_opted_in_thread_and_the_authors_controls(): void
    {
        $manager = $this->actor('manager@example.test');
        $visitor = $this->actor('visitor@example.test');
        $this->requestAs($manager, 'POST', '/api/workspaces/', ['name' => 'Team', 'slug' => 'team'])->assertCreated();
        $projects = '/api/workspaces/team/projects/';
        $project = $this->requestAs($manager, 'POST', $projects, ['name' => 'One', 'identifier' => 'ONE'])->assertCreated()->json('id');
        $other = $this->requestAs($manager, 'POST', $projects, ['name' => 'Two', 'identifier' => 'TWO'])->assertCreated()->json('id');
        $issue = $this->requestAs($manager, 'POST', $projects.$project.'/issues/', ['name' => 'Visible'])->assertCreated()->json('id');
        $otherIssue = $this->requestAs($manager, 'POST', $projects.$other.'/issues/', ['name' => 'Other'])->assertCreated()->json('id');
        $private = $projects.$project.'/issues/'.$issue.'/comments/';
        $note = $this->requestAs($manager, 'POST', $private, ['comment_html' => '<p>Internal only</p>'])->assertCreated()->json('id');
        $boards = $projects.$project.'/project-deploy-boards/';
        $board = $this->requestAs($manager, 'POST', $boards, ['is_comments_enabled' => true])->assertOk()->json();
        $published = '/api/public/anchor/'.$board['anchor'].'/issues/';
        $thread = $published.$issue.'/comments/';
        $this->getJson($thread)->assertOk()->assertExactJson([]);
        $this->getJson($thread.$note.'/')->assertNotFound()->assertDontSee('Internal only');
        $this->requestAs($visitor, 'POST', $published.$otherIssue.'/comments/', ['comment_html' => '<p>Other</p>'])->assertNotFound();
        $csrf = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $this->call('POST', $thread, ['comment_html' => '<p>Denied</p>', 'csrfmiddlewaretoken' => $csrf->json('csrf_token')],
            ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()])->assertUnauthorized();
        $this->call('POST', $thread, ['comment_html' => '<p>Denied</p>'], $visitor[1])->assertForbidden();
        $id = $this->requestAs($visitor, 'POST', $thread, ['comment_html' => '<p>Feedback</p>', 'access' => 'INTERNAL',
            'actor' => $manager[0]])->assertCreated()->assertJsonPath('access', 'EXTERNAL')->assertJsonPath('actor', $visitor[0])
            ->assertJsonPath('mayEdit', true)->json('id');
        $this->getJson($thread)->assertJsonCount(1)->assertJsonPath('0.mayEdit', false)->assertDontSee('Internal only');
        $this->requestAs($manager, 'PATCH', $thread.$id.'/', ['comment_html' => '<p>Other actor</p>'])->assertForbidden();
        $this->requestAs($manager, 'DELETE', $thread.$id.'/')->assertForbidden();
        $this->requestAs($visitor, 'DELETE', $thread.$note.'/')->assertNotFound();
        $this->requestAs($visitor, 'GET', $private)->assertForbidden();
        $this->requestAs($visitor, 'PATCH', $thread.$id.'/', ['comment_html' => '<p><em>Revised</em></p>'])->assertOk()->assertJsonPath('comment_stripped', 'Revised');
        $this->requestAs($manager, 'GET', $private.$id.'/')->assertJsonPath('mayEdit', true)->assertJsonPath('access', 'EXTERNAL');
        $this->requestAs($manager, 'PATCH', $boards.$board['id'].'/', ['is_comments_enabled' => false])->assertOk();
        $this->getJson($thread)->assertNotFound()->assertDontSee('Revised');
        $this->requestAs($visitor, 'DELETE', $thread.$id.'/')->assertNotFound();
        $this->requestAs($manager, 'PATCH', $boards.$board['id'].'/', ['is_comments_enabled' => true])->assertOk();
        $this->requestAs($visitor, 'DELETE', $thread.$id.'/')->assertNoContent();
        $this->getJson($thread.$id.'/')->assertNotFound();
        $this->requestAs($manager, 'DELETE', $boards.$board['id'].'/')->assertNoContent();
        $this->getJson($thread)->assertNotFound();
        $this->requestAs($visitor, 'POST', $thread, ['comment_html' => '<p>Unpublished</p>'])->assertNotFound();
    }

    public function test_assignments_and_comments_follow_the_current_team_project_and_issue(): void
    {
        $owner = $this->actor('owner@example.test');
        $member = $this->actor('member@example.test');
        $guest = $this->actor('guest@example.test');
        $other = $this->actor('other@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Team', 'slug' => 'team'])->assertCreated()->json('id');
        $projects = '/api/workspaces/team/projects/';
        $project = $this->requestAs($owner, 'POST', $projects, ['name' => 'Product', 'identifier' => 'PN'])->assertCreated()->json('id');
        $this->requestAs($other, 'POST', '/api/workspaces/', ['name' => 'Other', 'slug' => 'other'])->assertCreated();
        $otherProject = $this->requestAs($other, 'POST', '/api/workspaces/other/projects/', ['name' => 'Other', 'identifier' => 'OT'])->json('id');
        $otherItem = $this->requestAs($other, 'POST', '/api/workspaces/other/projects/'.$otherProject.'/issues/', ['name' => 'Other'])->json('id');
        foreach ([[$member, 15], [$guest, 5]] as [$account, $role]) {
            \App\Workspaces\Workspaces::addMember($workspace, $account[0], $role, $owner[0]);
            \App\Workspaces\Projects::addMember($workspace, $project, $account[0], $role, $owner[0]);
        }
        $items = $projects.$project.'/issues/';
        $this->requestAs($owner, 'POST', $items, ['name' => 'Invalid', 'assignee_ids' => [$other[0]]])->assertBadRequest();
        $issue = $this->requestAs($owner, 'POST', $items, ['name' => '共同作業', 'assignee_ids' => [$member[0]]])
            ->assertCreated()->assertJsonPath('assignee_ids.0', $member[0])->json('id');
        $item = $items.$issue.'/';
        $this->requestAs($owner, 'PATCH', $item, ['assignee_ids' => []])->assertNoContent();
        $this->requestAs($owner, 'PATCH', $item, ['assignee_ids' => [$owner[0], $member[0]]])->assertNoContent();
        $this->requestAs($owner, 'PATCH', $item, ['name' => 'Must rollback', 'assignee_ids' => [$guest[0]]])->assertBadRequest();
        $this->requestAs($owner, 'GET', $item)->assertJsonPath('name', '共同作業')->assertJsonCount(2, 'assignee_ids');
        $comments = $item.'comments/';
        $this->requestAs($guest, 'GET', $comments)->assertNotFound();
        $this->requestAs($owner, 'POST', $items.$otherItem.'/comments/', ['comment_html' => '<p>Unrelated</p>'])->assertNotFound();
        $this->requestAs($member, 'POST', $comments, ['comment_html' => '<p>  </p>'])->assertBadRequest();
        $comment = $this->requestAs($member, 'POST', $comments, ['comment_html' => '<p onclick="ignore()">相談 <strong>です</strong></p><script>hidden()</script>'])
            ->assertCreated()->assertJsonPath('comment_html', '<p>相談 <strong>です</strong></p>')->assertJsonPath('comment_stripped', '相談 です')
            ->assertJsonPath('actor_detail.id', $member[0])->assertJsonPath('mayEdit', true)->json('id');
        $path = $comments.$comment.'/';
        $this->requestAs($member, 'PATCH', $path, ['comment_html' => '<p>更新</p>'])->assertOk()->assertJsonPath('comment_stripped', '更新');
        $this->requestAs($owner, 'PATCH', $projects.$project.'/', ['guest_view_all_features' => true])->assertOk();
        $this->requestAs($guest, 'GET', $comments)->assertJsonPath('0.mayEdit', false)->assertJsonPath('0.mayDelete', false);
        $this->requestAs($guest, 'DELETE', $path)->assertForbidden();
        $reply = $this->requestAs($guest, 'POST', $comments, ['comment_html' => '<p>確認しました</p>'])->assertCreated()->json('id');
        $this->requestAs($member, 'PATCH', $comments.$reply.'/', ['comment_html' => '<p>Denied</p>'])->assertForbidden();
        $this->requestAs($owner, 'DELETE', $comments.$reply.'/')->assertNoContent();
        $this->requestAs($guest, 'GET', $comments.$reply.'/')->assertNotFound();
        $this->requestAs($owner, 'PATCH', $path, ['comment_html' => '<p>管理者編集</p>'])->assertOk()->assertJsonPath('actor', $member[0]);
        $this->assertDatabaseHas('issue_activities', ['issue_id' => $issue, 'issue_comment_id' => $comment, 'verb' => 'updated']);
        $key = 'fixture_'.bin2hex(random_bytes(20));
        DB::table('api_tokens')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $member[0], 'workspace_id' => $workspace,
            'is_active' => true, 'user_type' => 0, 'label' => 'team-client', 'description' => '', 'token' => $key, 'created_at' => now(), 'updated_at' => now()]);
        $externalItem = '/api/v1/workspaces/team/projects/'.$project.'/work-items/'.$issue.'/';
        $client = function ($method, $url, $input = []) use ($key) {
            $this->refreshApplication();
            return $this->call($method, $url, $input, [], [], ['HTTP_X_API_KEY' => $key, 'HTTP_ACCEPT' => 'application/json']);
        };
        $client('PATCH', $externalItem, ['assignees' => [$owner[0]]])->assertOk()->assertJsonPath('assignees.0', $owner[0]);
        $client('GET', $externalItem.'comments/?per_page=1')->assertOk()->assertJsonPath('results.0.id', $comment)->assertJsonPath('total_count', 1);
        $apiComment = $client('POST', $externalItem.'comments/', ['comment_html' => '<p>Client</p>'])->assertCreated()->json('id');
        $client('PATCH', $externalItem.'comments/'.$apiComment.'/', ['comment_html' => '<p>Fixed</p>'])->assertOk();
        $client('DELETE', $externalItem.'comments/'.$apiComment.'/')->assertNoContent();
        DB::table('project_members')->where('member_id', $member[0])->where('project_id', $project)->update(['is_active' => false]);
        $this->requestAs($member, 'DELETE', $path)->assertForbidden();
        $client('GET', $externalItem.'comments/')->assertForbidden();
        $this->requestAs($owner, 'PATCH', $item, ['assignee_ids' => [$member[0]]])->assertBadRequest();
        $this->requestAs($owner, 'DELETE', $path)->assertNoContent();
        $this->requestAs($owner, 'GET', $comments)->assertExactJson([]);
    }

    public function test_project_planning_groups_track_issue_moves_and_project_permissions(): void
    {
        $owner = $this->actor('planner@example.test');
        $other = $this->actor('outsider@example.test');
        $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Plan', 'slug' => 'plan'])->assertCreated();
        $projects = '/api/workspaces/plan/projects/';
        $project = $this->requestAs($owner, 'POST', $projects, ['name' => 'Product', 'identifier' => 'PN'])->json('id');
        $base = $projects.$project.'/';
        $issue = $this->requestAs($owner, 'POST', $base.'issues/', ['name' => 'Task'])->assertCreated()->json('id');
        foreach (['cycles' => 'cycle-issues', 'modules' => 'issues'] as $kind => $relation) {
            $path = $base.$kind.'/';
            $this->requestAs($other, 'GET', $path)->assertForbidden();
            $group = $this->requestAs($owner, 'POST', $path, ['name' => 'First'])->assertCreated()->assertJsonPath('total_issues', 0)->json('id');
            $this->requestAs($owner, 'PATCH', $path.$group.'/', ['name' => 'Release'])->assertOk();
            $assign = $path.$group.'/'.$relation.'/';
            $this->requestAs($owner, 'POST', $assign, ['issues' => [$issue]])->assertCreated();
            $this->requestAs($owner, 'POST', $assign, ['issues' => [$issue]])->assertCreated();
            $this->requestAs($owner, 'GET', $path)->assertJsonPath('0.total_issues', 1)->assertJsonPath('0.name', 'Release');
            $this->assertSame(1, DB::table('issue_activities')->where('field', $kind)->where('issue_id', $issue)->count());
            $this->requestAs($owner, 'DELETE', $assign.$issue.'/')->assertNoContent();
            $this->requestAs($owner, 'GET', $path.$group.'/')->assertJsonPath('total_issues', 0);
            $this->requestAs($owner, 'DELETE', $path.$group.'/')->assertNoContent();
            $this->requestAs($owner, 'GET', $path)->assertExactJson([]);
        }
    }

    public function test_invitation_delivery_role_change_and_removal_use_the_same_member_cookie(): void
    {
        $owner = $this->actor('owner@example.test');
        $guest = $this->actor('guest@example.test');
        $wrong = $this->actor('wrong@example.test');
        $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Team', 'slug' => 'team'])->assertCreated();
        DB::table('instance_configurations')->where('key', 'EMAIL_HOST')->update(['value' => 'mail.test']);
        $url = '/api/workspaces/team/invitations/';
        $input = ['emails' => [['email' => 'guest@example.test', 'role' => 5]]];
        $this->requestAs($owner, 'POST', $url, $input)->assertOk();
        $this->requestAs($owner, 'POST', $url, $input)->assertOk();
        $invite = DB::table('workspace_member_invites')->where('email', 'guest@example.test')->first();
        $this->assertDatabaseCount('laravel_membership_deliveries', 1);
        $this->assertDatabaseHas('laravel_membership_deliveries', ['id' => $invite->id, 'state' => 'pending']);
        $link = $url.$invite->id.'/join/';
        $this->getJson($link)->assertOk()->assertJsonPath('workspace.slug', 'team')->assertDontSee($invite->token);
        $this->requestAs($wrong, 'POST', $link, ['token' => $invite->token, 'accepted' => true])->assertForbidden();
        $this->requestAs($guest, 'POST', $link, ['token' => $invite->token, 'accepted' => true])->assertOk();
        $this->requestAs($guest, 'GET', '/api/users/me/workspaces/')->assertJsonPath('0.role', 5);
        $member = DB::table('workspace_members')->where('member_id', $guest[0])->value('id');
        $path = '/api/workspaces/team/members/'.$member.'/';
        $this->requestAs($owner, 'PATCH', $path, ['role' => 15])->assertOk()->assertJsonPath('role', 15);
        $this->requestAs($guest, 'GET', '/api/users/me/workspaces/')->assertJsonPath('0.role', 15);
        $this->requestAs($owner, 'DELETE', $path)->assertNoContent();
        $this->requestAs($guest, 'GET', '/api/users/me/workspaces/')->assertExactJson([]);
        $this->requestAs($guest, 'GET', '/api/workspaces/team/members/')->assertForbidden();
    }

    public function test_planning_restored_membership_ids_and_external_project_scope(): void
    {
        $owner = $this->actor('owner@example.test');
        $guest = $this->actor('guest@example.test');
        $w = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Roadmap', 'slug' => 'roadmap'])->assertCreated()->json('id');
        \App\Workspaces\Workspaces::addMember($w, $guest[0], 15, $owner[0]);
        $projects = '/api/workspaces/roadmap/projects/';
        $key = 'fixture_'.bin2hex(random_bytes(20));
        DB::table('api_tokens')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $owner[0], 'workspace_id' => $w,
            'is_active' => true, 'user_type' => 0, 'label' => 'fixture', 'description' => '', 'token' => $key, 'created_at' => now(), 'updated_at' => now()]);
        $v1 = function ($method, $url, $data = []) use ($key) {
            $this->refreshApplication();
            return $this->call($method, '/api/v1/'.substr($url, 5), $data, [], [], ['HTTP_X_API_KEY' => $key, 'HTTP_ACCEPT' => 'application/json']);
        };
        foreach (['ONE', 'TWO'] as $name) {
            $id = $this->requestAs($owner, 'POST', $projects, ['name' => $name, 'identifier' => $name, 'cycle_view' => true, 'module_view' => true])->assertCreated()->json('id');
            $path = $projects.$id.'/';
            $cycle = $this->requestAs($owner, 'POST', $path.'cycles/', ['name' => $name])->assertCreated()->json('id');
            $issue = $this->requestAs($owner, 'POST', $path.'issues/', ['name' => 'Item'])->assertCreated()->json('id');
            $links = $path.'cycles/'.$cycle.'/cycle-issues/';
            $membership = $v1('POST', $links, ['issues' => [$issue]])->assertOk()->assertJsonPath('0.issue', $issue)->json('0.id');
            $cases[$name] = compact('path', 'cycle', 'issue', 'membership');
        }
        $mine = $cases['ONE'];
        $foreign = $cases['TWO'];
        $module = $this->requestAs($owner, 'POST', $mine['path'].'modules/', ['name'=>'Filtered module'])->assertCreated()->json('id');
        $this->requestAs($owner, 'POST', $mine['path'].'modules/'.$module.'/issues/', ['issues'=>[$mine['issue']]])->assertSuccessful();
        $this->requestAs($owner, 'POST', $mine['path'].'issues/', ['name'=>'Unassigned work'])->assertCreated();
        foreach (['module='.$module, 'cycle='.$mine['cycle']] as $filter) {
            $this->requestAs($owner, 'GET', $mine['path'].'issues/?'.$filter)->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.id',$mine['issue']);
        }
        $this->requestAs($owner, 'GET', $mine['path'].'issues/?cycle='.$foreign['cycle'])->assertOk()->assertJsonCount(0,'results');
        $target = $v1('POST', $mine['path'].'cycles/', ['name' => 'Next'])->assertCreated()->json('id');
        $move = $mine['path'].'cycles/'.$target.'/cycle-issues/';
        $v1('POST', $move, ['issues' => [$mine['issue'], $foreign['issue']]])->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $mine['membership']);
        $this->assertDatabaseHas('cycle_issues', ['id' => $foreign['membership'], 'cycle_id' => $foreign['cycle'], 'deleted_at' => null]);
        $this->assertDatabaseHas('issue_activities', ['issue_id' => $mine['issue'], 'old_identifier' => $mine['cycle'], 'new_identifier' => $target]);
        $this->requestAs($guest, 'GET', '/api/workspaces/roadmap/cycles/')->assertOk()->assertExactJson([]);
        $this->requestAs($owner, 'GET', '/api/workspaces/roadmap/cycles/')->assertOk()->assertJsonCount(3);
        $after = $v1('POST', $mine['path'].'cycles/', ['name' => 'Following', 'start_date' => '2031-02-02', 'end_date' => '2031-02-04'])->json('id');
        $this->requestAs($owner, 'GET', $mine['path'].'cycles/'.$target.'/progress/')->assertOk()->assertJsonPath('backlog_issues', 1);
        $this->requestAs($owner, 'POST', $mine['path'].'cycles/date-check/', ['start_date' => '2031-02-01', 'end_date' => '2031-02-03'])
            ->assertOk()->assertJsonPath('status', false);
        $this->requestAs($owner, 'GET', $mine['path'].'cycles/'.$after.'/analytics/')->assertOk()->assertJsonPath('completion_chart.2031-02-03', null);
        $transfer = $mine['path'].'cycles/'.$target.'/transfer-issues/';
        $v1('POST', $transfer, ['new_cycle_id' => $foreign['cycle']])->assertNotFound();
        $v1('POST', $transfer, ['new_cycle_id' => $after])->assertOk();
        $v1('POST', $transfer, ['new_cycle_id' => $after])->assertOk();
        $this->assertDatabaseHas('cycle_issues', ['id' => $mine['membership'], 'cycle_id' => $after, 'deleted_at' => null]);
        $this->requestAs($owner, 'GET', $mine['path'].'cycles/'.$target.'/progress/')->assertOk()->assertJsonPath('total_issues', 1);
        $this->requestAs($owner, 'GET', $mine['path'].'cycles/'.$after.'/cycle-issues/')->assertOk()->assertJsonPath('results.0.id', $mine['issue']);
        $prev = $v1('GET', $mine['path'].'cycles/?per_page=1')->assertOk()->assertJsonPath('next_page_results', true)->json('next_cursor');
        $v1('GET', $mine['path'].'cycles/?per_page=1&cursor='.$prev)->assertOk()->assertJsonPath('prev_page_results', true);
        $module = $v1('POST', $mine['path'].'modules/', ['name' => 'Phase', 'status' => 'completed', 'members' => [$owner[0]]])
            ->assertCreated()->assertJsonPath('members.0', $owner[0])->json('id');
        $this->requestAs($owner, 'POST', $mine['path'].'user-favorite-modules/', ['module' => $module])->assertNoContent();
        $this->requestAs($owner, 'GET', $mine['path'].'modules/')->assertJsonPath('0.is_favorite', true);
        $v1('POST', $mine['path'].'modules/'.$module.'/archive/')->assertOk();
        $v1('GET', $mine['path'].'archived-modules/')->assertJsonPath('results.0.total_issues', 0);
        $v1('DELETE', $mine['path'].'archived-modules/'.$module.'/unarchive/')->assertNoContent();
        $props = $mine['path'].'modules/'.$module.'/user-properties/';
        $this->requestAs($owner, 'GET', $props)->assertJsonPath('display_filters.layout', 'list');
        $this->requestAs($owner, 'PATCH', $props, ['display_filters' => ['layout' => 'kanban']])->assertCreated();
        $this->requestAs($owner, 'GET', $props)->assertJsonPath('display_filters.layout', 'kanban');
    }

    public function test_workspace_owner_creates_project_and_revocation_takes_effect_on_the_same_cookie(): void
    {
        $owner = $this->actor('owner@example.test');
        $other = $this->actor('other@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => '開発', 'slug' => 'dev'])
            ->assertCreated()->assertJsonPath('role', 20)->assertJsonPath('total_members', 1)->json();
        $this->requestAs($other, 'GET', '/api/users/me/workspaces/')->assertExactJson([]);
        $url = '/api/workspaces/dev/projects/';
        $project = $this->requestAs($owner, 'POST', $url, ['name' => 'New Project Test', 'identifier' => 'npt'])
            ->assertCreated()->assertJsonPath('identifier', 'NPT')->assertJsonPath('member_role', 20)->json();
        $this->assertDatabaseHas('project_members', ['member_id' => $owner[0], 'project_id' => $project['id'], 'role' => 20, 'is_active' => true]);
        $this->assertDatabaseHas('project_user_properties', ['user_id' => $owner[0], 'project_id' => $project['id']]);
        self::assertSame(['未対応', '未着手', '進行中', '完了', '中止'], DB::table('states')->where('project_id', $project['id'])
            ->where('group', '!=', 'triage')->orderBy('sequence')->pluck('name')->all());
        $this->requestAs($owner, 'GET', $url)->assertJsonPath('0.id', $project['id']);
        $this->requestAs($other, 'GET', $url)->assertForbidden();
        $this->requestAs($owner, 'POST', $url, ['name' => 'new', 'identifier' => 'new', 'project_lead' => $other[0]])->assertBadRequest();
        $jobs = DB::table('laravel_mail_jobs')->where('queue', 'domain')->count();
        self::assertSame(2, $jobs);
        DB::table('workspace_members')->where('workspace_id', $workspace['id'])->where('member_id', $owner[0])->update(['role' => 5]);
        $this->requestAs($owner, 'POST', $url, ['name' => 'Another', 'identifier' => 'A'])->assertForbidden();
        DB::table('workspace_members')->where('workspace_id', $workspace['id'])->update(['is_active' => false]);
        $this->requestAs($owner, 'GET', $url)->assertForbidden();
        $this->requestAs($owner, 'GET', '/api/users/me/workspaces/')->assertExactJson([]);
        $this->assertDatabaseCount('projects', 1);
        self::assertSame($jobs, DB::table('laravel_mail_jobs')->where('queue', 'domain')->count());
    }
}
