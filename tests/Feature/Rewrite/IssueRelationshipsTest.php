<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueRelationshipsTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;
    private const BASE = '/api/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014/issues/';

    public function test_parent_relations_and_external_links_use_scoped_transactional_mutations(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done'=>true]);
        DB::table('users')->where('email','guest@example.test')->update(['password'=>DjangoPassword::encode('synthetic-fixture-password')]);
        $owner=$this->loginFixtureAccount('owner@example.test');
        $guest=$this->loginFixtureAccount('guest@example.test');
        $api=function (string $method,string $url,array $fields=[],?array $identity=null) use($owner) {
            $this->refreshApplication();
            [$cookies,$token]=$identity??$owner;
            return $this->call($method,$url,$fields,$cookies,[],['HTTP_X_CSRFTOKEN'=>$token,'HTTP_ACCEPT'=>'application/json']);
        };
        $ids=[];
        foreach (['One','Two','Three'] as $name) {
            $ids[]=$api('POST',self::BASE,['name'=>$name])->assertCreated()->json('id');
        }
        [$a,$b,$c]=$ids;
        $path=fn(string $id)=>self::BASE.$id.'/';
        $api('POST',$path($a).'sub-issues/',['sub_issue_ids'=>[$b]])->assertOk()->assertJsonPath('sub_issues.0.id',$b);
        $api('PATCH',$path($c),['parent'=>$b])->assertNoContent();
        $picker = str_replace('/issues/', '/search-issues/?', self::BASE);
        $api('GET', $picker.'parent=true&issue_id='.$a.'&search=Three')->assertExactJson([]);
        $api('GET', $picker.'sub_issue=true&issue_id='.$c.'&search=One')->assertExactJson([]);
        $api('PATCH',$path($a),['parent_id'=>$c])->assertStatus(400);
        $api('GET',$path($a))->assertOk()->assertJsonPath('parent_id',null);
        $api('GET',$path($b))->assertOk()->assertJsonPath('parent_id',$a);
        $api('PATCH',$path($c),['parent'=>null])->assertNoContent();
        $api('POST',$path($a).'sub-issues/',['sub_issue_ids'=>[$c,(string)Str::uuid()]])->assertStatus(400);
        $api('GET',$path($c))->assertOk()->assertJsonPath('parent_id',null);
        $api('POST',$path($a).'issue-relation/',['issues'=>[$c],'relation_type'=>'blocking'])->assertCreated()->assertJsonPath('0.id',$c);
        $api('GET',$path($c).'issue-relation/')->assertOk()->assertJsonPath('blocked_by.0.id',$a);
        $api('POST',$path($c).'issue-relation/',['issues'=>[$a],'relation_type'=>'blocked_by'])->assertCreated();
        $this->assertSame(1,DB::table('issue_relations')->whereIn('issue_id',[$a,$c])->whereNull('deleted_at')->count());
        $api('POST',$path($a).'issue-relation/',['issues'=>[$b,(string)Str::uuid()],'relation_type'=>'duplicate'])->assertStatus(400);
        $api('GET',$path($a).'issue-relation/')->assertJsonCount(0,'duplicate');
        $api('POST',$path($c).'remove-relation/',['related_issue'=>$a])->assertNoContent();
        $api('GET',$path($a).'issue-relation/')->assertJsonCount(0,'blocking');
        $projectRoot = '/api/workspaces/rewrite-fixture/projects/';
        $otherProject = $api('POST', $projectRoot, ['name' => 'Partner team', 'identifier' => 'PARTNER'])->assertCreated()->json('id');
        $otherIssue = $api('POST', $projectRoot.$otherProject.'/issues/', ['name' => 'Partner delivery'])->assertCreated()->json('id');
        $api('PATCH', $path($c), ['parent' => $otherIssue])->assertStatus(400);
        $api('POST', $path($a).'sub-issues/', ['sub_issue_ids' => [$otherIssue]])->assertStatus(400);
        $api('POST', $path($a).'issue-relation/', ['relation_type' => 'relates_to', 'issues' => [$otherIssue]])->assertCreated();
        $api('GET', $path($a).'issue-relation/')->assertJsonPath('relates_to.0.project_id', $otherProject);
        $membership = DB::table('project_members')->where('project_id', $otherProject)
            ->where('member_id', DB::table('users')->where('email', 'owner@example.test')->value('id'));
        $membership->update(['role' => 5]);
        $api('GET', $picker.'workspace_search=true&issue_relation=true&issue_id='.$b.'&search=Partner')->assertExactJson([]);
        $api('POST', $path($a).'remove-relation/', ['related_issue' => $otherIssue])->assertForbidden();
        $membership->update(['is_active' => false]);
        $api('GET', $path($a).'issue-relation/')->assertJsonCount(0, 'relates_to');
        $api('POST', $path($a).'remove-relation/', ['related_issue' => $otherIssue])->assertNotFound();
        $api('POST', $path($b).'issue-relation/', ['relation_type' => 'blocking', 'issues' => [$otherIssue]])->assertStatus(400);
        $api('GET', $path($a).'history/')->assertDontSee($otherIssue);
        $api('POST', $path($otherIssue).'issue-links/', ['url' => 'https://example.test/'])->assertNotFound();
        $link=$api('POST',$path($a).'issue-links/',['url'=>'example.test/path','title'=>'Context'])->assertCreated()->assertJsonPath('url','http://example.test/path')->json('id');
        $api('PATCH',$path($a).'issue-links/'.$link.'/', ['title'=>'Runbook'])->assertOk()->assertJsonPath('title','Runbook');
        $api('GET',$path($b).'issue-links/'.$link.'/')->assertNotFound();
        $api('POST',$path($a).'issue-links/',['url'=>'http://example.test/path'])->assertStatus(400);
        $api('POST',$path($a).'issue-links/',['url'=>'javascript:alert(1)'])->assertStatus(400);
        $api('GET',$path($a))->assertOk()->assertJsonPath('link_count',1);
        $api('GET',$path($a).'issue-links/',[],$guest)->assertNotFound();
        DB::table('issues')->where('id',$a)->update(['created_by_id'=>DB::table('users')->where('email','guest@example.test')->value('id')]);
        $api('GET',$path($a).'issue-links/',[],$guest)->assertOk()->assertJsonPath('0.id',$link);
        $api('DELETE',$path($a).'issue-links/'.$link.'/',[],$guest)->assertForbidden();
        $api('POST',$path($a).'issue-relation/',['relation_type'=>'duplicate','issues'=>[$c]],$guest)->assertForbidden();
        $api('PATCH',$path($a),['parent_id'=>$c],$guest)->assertForbidden();
        $api('DELETE',$path($a).'issue-links/'.$link.'/')->assertNoContent();
        $api('GET',$path($a).'issue-links/')->assertOk()->assertJsonCount(0);
        $api('GET',$path($a).'history/')->assertOk()->assertJsonFragment(['field'=>'link'])->assertJsonFragment(['field'=>'relation']);
    }

    public function test_v1_keys_get_paginated_link_aliases_and_visible_project_relations(): void
    {
        $this->restoreDomain();
        $project = '00000000-0000-0000-0000-000000000014';
        $base = '/api/v1/workspaces/rewrite-fixture/projects/'.$project.'/';
        $owner = ['X-Api-Key' => 'fixture-key-owner'];
        $guest = ['X-Api-Key' => 'fixture-key-guest'];
        $item = $this->postJson($base.'work-items/', ['name' => 'External'], $owner)->assertCreated()->json('id');
        $other = $this->postJson($base.'issues/', ['name' => 'Milestone'], $owner)->assertCreated()->json('id');
        $path = $base.'work-items/'.$item.'/';
        $links = $path.'links/';
        $id = $this->postJson($links, ['url'=>'https://example.test/document','title'=>'Doc'], $owner)->assertCreated()->json('id');
        $this->getJson($links.'?fields=id,title&per_page=1',$owner)->assertOk()->assertJsonPath('total_count',1)
            ->assertJsonPath('results.0', ['id'=>$id,'title'=>'Doc']);
        $this->getJson($base.'issues/'.$item.'/links/'.$id.'/?fields=id,issue,project&expand=issue,project',$owner)->assertOk()
            ->assertJsonPath('issue.id',$item)->assertJsonPath('project.id',$project)->assertJsonMissingPath('title');
        $this->patchJson($base.'issues/'.$item.'/links/'.$id.'/', ['title'=>'Revision'], $owner)->assertOk()->assertJsonPath('title','Revision');
        $this->getJson($links.'?cursor=invalid',$owner)->assertStatus(400);
        $this->postJson($links,['url'=>'https://example.test/forbidden'],$guest)->assertNotFound();
        $this->postJson($path.'relations/', ['relation_type'=>'start_after','issues'=>[$other]], $owner)->assertCreated()
            ->assertJsonPath('0.id',$other)->assertJsonPath('0.relation_type','start_before');
        $this->getJson($path.'relations/',$owner)->assertOk()->assertJsonPath('start_after.0',['project_id'=>$project,'issue_id'=>$other]);
        $this->getJson($base.'work-items/'.$other.'/relations/',$owner)->assertOk()->assertJsonPath('start_before.0.issue_id',$item);
        $this->getJson($path.'relations/',$guest)->assertNotFound();
        $this->deleteJson($links.$id.'/', [], $owner)->assertNoContent();
        $this->getJson($links.$id.'/', $owner)->assertNotFound();
    }
}
