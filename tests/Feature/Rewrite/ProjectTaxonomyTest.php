<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProjectTaxonomyTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_admin_workflow_and_labels_persist_and_project_ids_roles_and_usage_are_enforced(): void
    {
        $owner = $this->actor('manager@example.test');
        $member = $this->actor('member@example.test');
        $guest = $this->actor('guest@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Team', 'slug' => 'team'])->json('id');
        $projects = '/api/workspaces/team/projects/';
        $one = $this->requestAs($owner, 'POST', $projects, ['name' => 'One', 'identifier' => 'ONE'])->json('id');
        $two = $this->requestAs($owner, 'POST', $projects, ['name' => 'Two', 'identifier' => 'TWO'])->json('id');
        foreach ([[$member, 15], [$guest, 5]] as [$user, $role]) {
            Workspaces::addMember($workspace, $user[0], $role, $owner[0]);
            Projects::addMember($workspace, $one, $user[0], $role, $owner[0]);
        }
        $base = $projects.$one.'/';
        $states = $base.'states/';
        $labels = $base.'issue-labels/';
        $this->requestAs($member, 'GET', $states)->assertOk()->assertJsonCount(5);
        $this->requestAs($guest, 'GET', $states.'?grouped=true')->assertJsonPath('started.0.order', 1);
        $triage = $this->requestAs($member, 'GET', $base.'intake-state/')->assertOk()->assertJsonPath('group', 'triage')->json('id');
        $this->requestAs($owner, 'PATCH', $states.$triage.'/', ['name' => 'Hidden'])->assertNotFound();
        $data = ['name' => '確認待ち', 'color' => '#663322', 'group' => 'started'];
        $this->requestAs($member, 'POST', $states, $data)->assertForbidden();
        $this->requestAs($guest, 'POST', $labels, ['name' => 'Guest'])->assertForbidden();
        $state = $this->requestAs($owner, 'POST', $states, $data)->assertOk()->json('id');
        $this->requestAs($owner, 'POST', $states, $data)->assertBadRequest();
        $this->requestAs($owner, 'POST', $states.$state.'/mark-default/')->assertNoContent();
        $this->assertSame(1, DB::table('states')->where('project_id', $one)->where('default', true)->whereNull('deleted_at')->count());
        $item = $this->requestAs($member, 'POST', $base.'issues/', ['name' => 'Task'])->assertCreated()->assertJsonPath('state_id', $state)->json('id');
        $this->requestAs($owner, 'DELETE', $states.$state.'/')->assertBadRequest();
        $foreign = $this->requestAs($owner, 'POST', $projects.$two.'/issue-labels/', ['name' => 'Foreign'])->assertCreated()->json('id');
        $parent = $this->requestAs($owner, 'POST', $labels, ['name' => 'Release', 'color' => '#882233'])->assertCreated()->json('id');
        $child = $this->requestAs($owner, 'POST', $labels, ['name' => 'QA', 'parent' => $parent])->assertCreated()->json('id');
        $this->requestAs($owner, 'PATCH', $labels.$parent.'/', ['parent' => $child])->assertBadRequest();
        $this->requestAs($owner, 'PATCH', $labels.$child.'/', ['parent' => $foreign])->assertBadRequest();
        $this->requestAs($guest, 'GET', $labels.$foreign.'/')->assertNotFound();
        $this->requestAs($member, 'PATCH', $base.'issues/'.$item.'/', ['label_ids' => [$parent, $child]])->assertNoContent();
        $this->requestAs($member, 'PATCH', $base.'issues/'.$item.'/', ['label_ids' => [$foreign]])->assertBadRequest();
        $this->requestAs($member, 'GET', $base.'issues/'.$item.'/')->assertJsonCount(2, 'label_ids');
        $this->requestAs($owner, 'DELETE', $labels.$parent.'/')->assertNoContent();
        $this->requestAs($owner, 'GET', $labels.$child.'/')->assertNotFound();
        $this->requestAs($member, 'GET', $base.'issues/'.$item.'/')->assertJsonCount(0, 'label_ids');
        $this->requestAs($owner, 'GET', $projects.$two.'/issue-labels/'.$foreign.'/')->assertOk();
        $this->requestAs($member, 'GET', '/team/settings/projects/'.$one.'/labels/')->assertOk()->assertViewHas('boot',
            fn ($boot) => $boot['screen'] === 'labels' && !$boot['mayWrite']);
        $this->requestAs($member, 'GET', '/team/settings/projects/'.$two.'/states/')->assertForbidden();
        $token = 'taxonomy_'.bin2hex(random_bytes(20));
        DB::table('api_tokens')->insert(['id' => (string) Str::uuid(), 'user_id' => $owner[0], 'workspace_id' => $workspace,
            'is_active' => true, 'user_type' => 0, 'label' => 'test', 'description' => '', 'token' => $token, 'created_at' => now(), 'updated_at' => now()]);
        $api = function ($method, $path, $input = []) use ($token, $base) {
            $this->refreshApplication();
            return $this->call($method, '/api/v1/'.substr($base, 5).$path, $input, [], [], ['HTTP_X_API_KEY' => $token, 'HTTP_ACCEPT' => 'application/json']);
        };
        $next = $api('POST', 'states/', ['name' => 'Approved', 'color' => '#116644', 'group' => 'completed', 'default' => true])
            ->assertOk()->assertJsonPath('default', true)->json('id');
        $api('GET', 'states/?per_page=1')->assertOk()->assertJsonPath('count', 1)->assertJsonPath('total_count', 7);
        $api('DELETE', 'states/'.$state.'/')->assertBadRequest();
        $api('PATCH', 'work-items/'.$item.'/', ['state' => $next])->assertOk();
        $api('DELETE', 'states/'.$state.'/')->assertNoContent();
        $label = $api('POST', 'labels/', ['name' => '外部', 'external_id' => 'A', 'external_source' => 'tracker'])->assertCreated()->json('id');
        $api('POST', 'labels/', ['name' => 'Different', 'external_id' => 'A', 'external_source' => 'tracker'])->assertConflict()->assertJsonPath('id', $label);
        $api('GET', 'labels/?fields=id,name')->assertJsonPath('results.0.id', $label)->assertJsonMissingPath('results.0.created_at');
        $api('GET', 'labels/?fields=id,workspace,created_by&expand=workspace,workspace,created_by')
            ->assertJsonPath('results.0.workspace.slug', 'team')->assertJsonPath('results.0.created_by.id', $owner[0]);
        $api('PATCH', 'work-items/'.$item.'/', ['labels' => [$label]])->assertOk()->assertJsonPath('labels.0', $label);
        $api('PATCH', 'labels/'.$label.'/', ['name' => 'Reviewed'])->assertOk()->assertJsonPath('name', 'Reviewed');
        $api('GET', 'labels/')->assertOk()->assertJsonPath('results.0.id', $label);
        $api('DELETE', 'labels/'.$label.'/')->assertNoContent();
        $api('GET', 'work-items/'.$item.'/')->assertJsonCount(0, 'labels');
        $this->requestAs($owner, 'POST', $base.'bulk-create-labels/', ['label_data' => [['name' => 'Reviewed'], ['name' => 'REVIEWED']]])
            ->assertCreated()->assertJsonCount(2, 'labels');
        $bulk = $this->requestAs($owner, 'GET', $labels)->assertJsonCount(1)->json('0.id');
        $this->requestAs($owner, 'PUT', $labels.$bulk.'/', ['name' => '一本化', 'color' => '#445566'])->assertOk();
        $this->requestAs($owner, 'PATCH', $states.$next.'/', ['group' => 'triage'])->assertBadRequest();
        $this->requestAs($member, 'POST', $base.'bulk-create-labels/', ['label_data' => [['name' => 'Denied']]])->assertForbidden();
        $this->requestAs($member, 'DELETE', $labels.$bulk.'/')->assertForbidden();
        $this->requestAs($owner, 'GET', $projects.$two.'/states/'.$next.'/')->assertNotFound();
        $this->refreshApplication();
        $this->assertDatabaseHas('labels', ['id' => $bulk, 'name' => '一本化', 'project_id' => $one]);
        $this->assertDatabaseHas('issue_activities', ['issue_id' => $item, 'field' => 'labels', 'new_identifier' => $label]);
        DB::table('project_members')->where('member_id', $owner[0])->where('project_id', $one)->update(['is_active' => false]);
        $api('POST', 'labels/', ['name' => 'Revoked'])->assertForbidden();
        $this->requestAs($owner, 'GET', '/team/settings/projects/'.$one.'/labels/')->assertForbidden();
    }
}
