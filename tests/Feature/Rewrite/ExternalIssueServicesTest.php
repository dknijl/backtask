<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class ExternalIssueServicesTest extends NativeDatabaseTestCase
{
    private const API = '/api/v1/workspaces/rewrite-fixture/';
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const OWNER = ['X-Api-Key' => 'fixture-key-owner'];
    private const GUEST = ['X-Api-Key' => 'fixture-key-guest'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->restoreDomain();
    }

    public function test_both_search_aliases_respect_guest_and_revoked_membership_and_scope_history_to_one_issue(): void
    {
        $root = self::API.'projects/'.self::PROJECT.'/issues/';
        $issue = $this->postJson($root, ['name' => 'Design in internal project'], self::OWNER)->assertCreated()->json('id');
        DB::table('issue_activities')->where('issue_id', $issue)->update(['created_at'=>now()->subMinute()]);
        $this->patchJson($root.$issue.'/', ['priority'=>'urgent'], self::OWNER)->assertOk();
        foreach (['issues','work-items'] as $alias) {
            $path = self::API.$alias.'/';
            $this->getJson($path.'search/?search=design', self::OWNER)->assertOk()->assertJsonCount(1,'issues')->assertJsonPath('issues.0.id',$issue);
            $this->getJson($path.'search/?search=REF-2', self::OWNER)->assertOk()->assertJsonPath('issues.0.project__identifier','REF');
            $this->getJson($path.'search/?search=design', self::GUEST)->assertOk()->assertJsonCount(0,'issues');
            $this->getJson($path.'REF-2/',self::OWNER)->assertOk()->assertJsonPath('id',$issue);
            $history = self::API.'projects/'.self::PROJECT.'/'.$alias.'/'.$issue.'/activities/';
            $id = $this->getJson($history.'?per_page=1&order_by=-created_at', self::OWNER)->assertOk()->assertJsonPath('total_results',2)
                ->assertJsonPath('results.0.field','priority')->json('results.0.id');
            $this->getJson($history.$id.'/?fields=id,field',self::OWNER)->assertExactJson(['id'=>$id,'field'=>'priority']);
            $this->getJson($history.$id.'/?fields=id,actor&expand=actor',self::OWNER)->assertOk()->assertJsonPath('actor.id','00000000-0000-0000-0000-000000000001');
            $this->getJson($history.$id.'/',self::GUEST)->assertNotFound();
            $this->getJson(str_replace($issue,'00000000-0000-0000-0000-00000000001e',$history).$id.'/',self::OWNER)->assertNotFound();
        }
        DB::table('project_members')->where('project_id',self::PROJECT)->update(['is_active'=>false]);
        $this->getJson(self::API.'issues/search/?search=design', self::OWNER)->assertOk()->assertJsonCount(0,'issues');
        $this->getJson($history,self::OWNER)->assertForbidden();
    }

    public function test_intake_access_uses_the_key_owner_and_accept_keeps_the_underlying_work_item(): void
    {
        $root = self::API.'projects/'.self::PROJECT.'/';
        $this->patchJson($root,['intake_view'=>true],self::OWNER)->assertOk();
        $queue = $root.'intake-issues/';
        $id = $this->postJson($queue,['issue'=>['name'=>'A guest report']],self::GUEST)->assertCreated()
            ->assertJsonPath('issue_detail.name','A guest report')->json('issue');
        $other = $this->postJson($queue,['issue'=>['name'=>'An admin report']],self::OWNER)->assertCreated()->json('issue');
        $this->getJson($queue,self::GUEST)->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.issue',$id);
        $this->getJson($queue.$other.'/',self::GUEST)->assertNotFound();
        $this->patchJson($queue.$id.'/', ['issue'=>['name'=>'More detail']],self::GUEST)->assertOk()->assertJsonPath('issue_detail.name','More detail');
        $this->patchJson($queue.$id.'/', ['status'=>1],self::GUEST)->assertForbidden();
        $this->patchJson($queue.$id.'/', ['status'=>1],self::OWNER)->assertOk()->assertJsonPath('status',1);
        $this->getJson($queue,self::OWNER)->assertOk()->assertJsonCount(2,'results');
        $this->deleteJson($queue.$id.'/',[],self::OWNER)->assertNoContent();
        $this->getJson($root.'issues/'.$id.'/',self::OWNER)->assertOk();
        $this->deleteJson($queue.$other.'/',[],self::OWNER)->assertNoContent();
        $this->assertNotNull(DB::table('issues')->where('id',$other)->value('deleted_at'));
    }

    public function test_cycle_link_and_format_discovery_are_scoped_to_the_key_holder(): void
    {
        $this->getJson(self::API.'.json',self::OWNER)->assertOk()->assertJsonStructure(['invitations']);
        $root = self::API.'projects/'.self::PROJECT.'/';
        $this->patchJson($root,['cycle_view'=>true],self::OWNER)->assertOk();
        $cycle = $this->postJson($root.'cycles/',['name'=>'Release'],self::OWNER)->assertCreated()->json('id');
        $link = $root.'cycles/'.$cycle.'/cycle-issues/';
        $id = '00000000-0000-0000-0000-00000000001e';
        $this->postJson($link,['issues'=>[$id]],self::OWNER)->assertOk();
        $this->getJson($link.$id.'/',self::OWNER)->assertOk()->assertJsonPath('cycle',$cycle)->assertJsonPath('issue',$id);
        $this->getJson($link.$id.'/',self::GUEST)->assertNotFound();
        $this->deleteJson($link.$id.'/',[],self::OWNER)->assertNoContent();
        $this->getJson($link.$id.'/',self::OWNER)->assertNotFound();
    }

    public function test_stickies_are_private_to_the_key_owner_and_round_trip_the_json_alias(): void
    {
        $path = self::API.'stickies';
        $snapshot = base64_encode("\x00\x01\x02\xffNOTE");
        $id = $this->postJson($path.'.json',['name'=>'review','description_binary'=>$snapshot,'description_html'=>'<p>Mine</p>'],self::OWNER)->assertCreated()->json('id');
        $this->getJson($path.'/?query=Mine',self::OWNER)->assertOk()->assertJsonPath('results.0.id',$id)->assertJsonPath('results.0.description_binary',$snapshot);
        $this->patchJson($path.'/'.$id.'/', ['description_binary'=>'!!'],self::OWNER)->assertStatus(400);
        $this->getJson($path.'.json',self::GUEST)->assertOk()->assertJsonCount(0,'results');
        $this->getJson($path.'/'.$id.'.json',self::GUEST)->assertNotFound();
        $this->putJson($path.'/'.$id.'/', ['name'=>'edited'], self::OWNER)->assertOk()->assertJsonPath('name','edited');
        $this->patchJson($path.'/'.$id.'.json', ['color'=>'blue'], self::OWNER)->assertOk()->assertJsonPath('color','blue');
        $this->deleteJson($path.'/'.$id.'/', [], self::OWNER)->assertNoContent();
        $this->getJson($path.'/'.$id.'/',self::OWNER)->assertNotFound();
    }
}
