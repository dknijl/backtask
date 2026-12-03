<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class WorkspaceSearchTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_editor_suggestions_and_issue_picker_follow_current_project_membership(): void
    {
        $owner = $this->actor('editor-owner@example.test');
        $member = $this->actor('editor-member@example.test');
        $guest = $this->actor('editor-guest@example.test');
        $ws = $this->requestAs($owner, 'POST', '/api/workspaces/', ['slug'=>'edit','name'=>'Editors'])->assertCreated()->json('id');
        Workspaces::addMember($ws, $member[0], 15, $owner[0]);
        Workspaces::addMember($ws, $guest[0], 5, $owner[0]);
        $base = '/api/workspaces/edit/';
        $create = fn ($name, $code, $network) => $this->requestAs($owner, 'POST', $base.'projects/', ['name'=>$name,'identifier'=>$code,'network'=>$network])->assertCreated()->json('id');
        $p = $create('Launch', 'LA', 0);
        $secret = $create('Confidential private', 'SECRET', 0);
        $discover = $create('Discoverable', 'PUB', 2);
        Projects::addMember($ws, $p, $member[0], 15, $owner[0]);
        Projects::addMember($ws, $p, $guest[0], 5, $owner[0]);
        $api = $base.'projects/'.$p.'/';
        $this->requestAs($owner, 'PATCH', $api, ['cycle_view'=>true,'module_view'=>true,'page_view'=>true])->assertOk();
        $issue = $this->requestAs($owner,'POST',$api.'issues/', ['name'=>'Launch work','priority'=>'high'])->assertCreated()->json('id');
        $child = $this->requestAs($owner,'POST',$api.'issues/', ['name'=>'Child','target_date'=>'2027-02-01'])->assertCreated()->json('id');
        DB::table('issues')->where('id', $child)->update(['parent_id'=>$issue]);
        $cycle = $this->requestAs($owner,'POST',$api.'cycles/', ['name'=>'Launch week'])->assertCreated()->json('id');
        $module = $this->requestAs($owner,'POST',$api.'modules/', ['name'=>'Launch plan'])->assertCreated()->json('id');
        $public = $this->requestAs($owner,'POST',$api.'pages/', ['name'=>'Launch notes','access'=>0])->assertCreated()->json('id');
        $private = $this->requestAs($owner,'POST',$api.'pages/', ['name'=>'Private review','access'=>1])->assertCreated()->json('id');
        $endpoint = $base.'entity-search/?';
        $types = 'query_type=user_mention,issue,project,cycle,module,page';
        $scoped = $endpoint.$types.'&project_id='.$p;
        $res = $this->requestAs($member,'GET',$scoped.'&query=Launch')->assertOk();
        $res->assertJsonPath('issue.0.id',$issue)->assertJsonPath('issue.0.project__identifier','LA')->assertJsonPath('issue.0.priority','high')
            ->assertJsonPath('cycle.0.id',$cycle)->assertJsonPath('cycle.0.status','DRAFT')->assertJsonPath('module.0.id',$module)
            ->assertJsonPath('page.0.id',$public)->assertJsonPath('page.0.projects__id',$p)->assertJsonPath('project.0.id',$p);
        $this->requestAs($member,'GET',$scoped.'&query=Private')->assertJsonCount(0,'page')->assertJsonCount(0,'project');
        $this->requestAs($owner,'GET',$scoped.'&query=Private')->assertJsonPath('page.0.id',$private);
        $this->requestAs($member,'GET',$endpoint.'query_type=project&query=Discover')->assertJsonPath('project.0.id',$discover);
        $this->requestAs($guest,'GET',$endpoint.'query_type=project&query=Discover')->assertJsonCount(0,'project');
        $this->requestAs($guest,'GET',$scoped.'&query=Launch')->assertJsonCount(0,'issue')->assertJsonCount(0,'page');
        $mentions = $this->requestAs($member,'GET',$endpoint.'project_id='.$p)->assertOk()->json('user_mention');
        $this->assertCount(3,$mentions);
        $this->assertEqualsCanonicalizing(['member__avatar_url','member__id','member__display_name'], array_keys($mentions[0]));
        $this->requestAs($member,'GET',$endpoint.$types.'&project_id='.$secret)->assertExactJson(array_fill_keys(['user_mention','issue','project','cycle','module','page'],[]));
        $picker = $api.'search-issues/?';
        $this->requestAs($member,'GET',$picker.'search=LA-1')->assertJsonPath('0.id',$issue)->assertJsonPath('0.state__group','backlog');
        $this->requestAs($member,'GET',$picker.'target_date=none')->assertJsonCount(1)->assertJsonPath('0.id',$issue);
        $this->requestAs($member,'GET',$picker.'parent=true&issue_id='.$issue)->assertExactJson([]);
        $this->requestAs($member,'GET',$picker.'sub_issue=true&issue_id='.$child)->assertExactJson([]);
        $this->requestAs($member,'GET',$picker.'issue_relation=true&issue_id='.$issue)->assertJsonPath('0.id',$child);
        DB::table('issue_relations')->insert(['id'=>(string) \Illuminate\Support\Str::uuid(),'created_at'=>now(),'updated_at'=>now(),
            'workspace_id'=>$ws,'project_id'=>$p,'issue_id'=>$child,'related_issue_id'=>$issue,'relation_type'=>'relates_to']);
        $this->requestAs($member,'GET',$picker.'issue_relation=true&issue_id='.$issue)->assertExactJson([]);
        $this->requestAs($owner,'POST',$api.'cycles/'.$cycle.'/cycle-issues/', ['issues'=>[$issue]])->assertSuccessful();
        $this->requestAs($owner,'POST',$api.'modules/'.$module.'/issues/', ['issues'=>[$child]])->assertSuccessful();
        $this->requestAs($member,'GET',$picker.'cycle=true')->assertJsonCount(1)->assertJsonPath('0.id',$child);
        $this->requestAs($member,'GET',$picker.'module='.$module)->assertJsonCount(1)->assertJsonPath('0.id',$issue);
        $foreignItem = $this->requestAs($owner,'POST',$base.'projects/'.$secret.'/issues/', ['name'=>'Confidential launch'])->assertCreated()->json('id');
        $this->requestAs($member,'GET',$picker.'workspace_search=true&search=Confidential')->assertExactJson([]);
        $this->requestAs($member,'GET',$picker.'issue_relation=true&workspace_search=true&issue_id='.$foreignItem)->assertNotFound();
        $this->requestAs($guest,'GET',$picker.'search=Launch')->assertExactJson([]);
        DB::table('project_members')->where('member_id',$member[0])->where('project_id',$p)->update(['is_active'=>false]);
        $this->requestAs($member,'GET',$scoped)->assertExactJson(array_fill_keys(['user_mention','issue','project','cycle','module','page'],[]));
        $this->requestAs($member,'GET',$picker.'workspace_search=true')->assertForbidden();
        $this->assertNotContains($member[0], array_column($this->requestAs($owner,'GET',$endpoint.'project_id='.$p)->json('user_mention'),'member__id'));
        DB::table('workspace_members')->where('member_id',$member[0])->where('workspace_id',$ws)->update(['is_active'=>false]);
        $this->requestAs($member,'GET',$endpoint.$types)->assertForbidden();
    }

    public function test_command_search_requires_current_membership_and_limits_guest_results(): void
    {
        $owner = $this->actor('search-owner@example.test');
        $guest = $this->actor('search-guest@example.test');
        $outside = $this->actor('search-outside@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Search team', 'slug' => 'search-team'])->json('id');
        $path = '/api/workspaces/search-team/';
        $project = $this->requestAs($owner, 'POST', $path.'projects/', ['name' => 'Design', 'identifier' => 'DES'])->json('id');
        Workspaces::addMember($workspace, $guest[0], 5, $owner[0]);
        Projects::addMember($workspace, $project, $guest[0], 5, $owner[0]);
        $api = $path.'projects/'.$project.'/';
        $issue = $this->requestAs($owner, 'POST', $api.'issues/', ['name'=>'Search team plans'])->assertSuccessful()->json('id');
        $search = $path.'search/?search=Search&workspace_search=true';
        $this->requestAs($owner, 'GET', $search)->assertOk()->assertJsonPath('results.issue.0.id', $issue)
            ->assertJsonPath('results.workspace.0.slug','search-team')->assertJsonCount(0,'results.module');
        $this->requestAs($guest,'GET',$search)->assertOk()->assertJsonCount(0,'results.issue');
        $this->requestAs($outside,'GET',$search)->assertForbidden();
        $this->requestAs($owner,'PATCH',$api,['page_view'=>true,'intake_view'=>true])->assertOk();
        $this->requestAs($owner,'POST',$api.'pages/',['name'=>'Search confidential notes','access'=>1])->assertCreated();
        $this->requestAs($owner,'POST',$api.'intake-issues/',['issue'=>['name'=>'Search private intake']])->assertOk();
        $this->requestAs($guest,'POST',$api.'intake-issues/',['issue'=>['name'=>'Search own intake']])->assertOk();
        $this->requestAs($guest,'GET',$search)->assertOk()->assertJsonCount(0,'results.page')
            ->assertJsonCount(1,'results.intake')->assertJsonPath('results.intake.0.name','Search own intake')
            ->assertDontSee('confidential notes')->assertDontSee('private intake');
        $this->requestAs($owner,'PATCH',$api,['guest_view_all_features'=>true])->assertOk();
        $this->requestAs($guest,'GET',$search)->assertJsonCount(0,'results.page')->assertJsonCount(2,'results.intake');
        DB::table('intakes')->where('project_id',$project)->update(['deleted_at'=>now()]);
        $this->requestAs($owner,'GET',$search)->assertOk()->assertJsonCount(0,'results.intake');
        $this->requestAs($guest,'GET',$path.'search/?entities=issue&search=DES-1')->assertJsonPath('results.issue.0.id',$issue);
        DB::table('project_members')->where('member_id',$guest[0])->where('project_id',$project)->update(['is_active'=>false]);
        $this->requestAs($guest,'GET',$search)->assertOk()->assertJsonCount(0,'results.issue')->assertJsonCount(0,'results.project')
            ->assertJsonCount(0,'results.intake')->assertJsonCount(0,'results.page');
    }
}
