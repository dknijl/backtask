<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class BacktaskStateReplacementTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_preview_confirm_and_replace_across_active_archived_deleted_and_draft_records(): void
    {
        $owner=$this->actor('manager@example.test');
        $member=$this->actor('member@example.test');
        $workspace=$this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Studio','slug'=>'studio'])->assertCreated()->json('id');
        $base='/api/workspaces/studio/';
        $project=$this->requestAs($owner,'POST',$base.'projects/',['name'=>'Release','identifier'=>'REL'])->assertCreated()->json('id');
        $other=$this->requestAs($owner,'POST',$base.'projects/',['name'=>'Other','identifier'=>'OT'])->assertCreated()->json('id');
        Workspaces::addMember($workspace,$member[0],15,$owner[0]);
        Projects::addMember($workspace,$project,$member[0],15,$owner[0]);
        $api=$base.'projects/'.$project.'/';
        $states=collect($this->requestAs($owner,'GET',$api.'states/')->json());
        $from=$states->firstWhere('default',true);
        $done=$states->firstWhere('group','completed');
        $path=$api.'states/'.$from['id'].'/replacement/';
        $this->requestAs($owner,'PATCH',$base.'backtask-mode/',['enabled'=>false])->assertOk();
        $this->requestAs($owner,'GET',$path)->assertNotFound();
        $this->requestAs($owner,'PATCH',$base.'backtask-mode/',['enabled'=>true])->assertOk();
        $this->requestAs($member,'GET',$path)->assertForbidden();
        $sort=$api.'states/';
        $extra=$this->requestAs($owner,'POST',$sort,['name'=>'次の手順','color'=>'#334455','group'=>$from['group']])->assertOk()->json('id');
        $this->requestAs($member,'POST',$sort.$extra.'/position/',['direction'=>'up'])->assertForbidden();
        $this->requestAs($owner,'POST',$sort.$extra.'/position/',['direction'=>'up'])->assertNoContent();
        $ordered=collect($this->requestAs($owner,'GET',$sort)->assertOk()->json())->where('group',$from['group'])->values();
        self::assertSame($extra,$ordered->first()['id']);
        $this->requestAs($owner,'POST',$sort.$extra.'/position/',['direction'=>'down'])->assertNoContent();
        $ids=[];
        foreach (['active','archived','trash'] as $kind) {
            $ids[$kind]=$this->requestAs($owner,'POST',$api.'issues/',['name'=>$kind,'state_id'=>$from['id']])->assertCreated()->json('id');
        }
        DB::table('issues')->where('id',$ids['archived'])->update(['archived_at'=>now()->toDateString()]);
        DB::table('issues')->where('id',$ids['trash'])->update(['deleted_at'=>now()]);
        $draft=$this->requestAs($owner,'POST',$base.'draft-issues/',['name'=>'Draft','project_id'=>$project,'state_id'=>$from['id']])->assertCreated()->json('id');
        $preview=$this->requestAs($owner,'GET',$path)->assertOk()->assertJsonPath('counts.active',1)->assertJsonPath('counts.archived',1)
            ->assertJsonPath('counts.deleted',1)->assertJsonPath('counts.drafts',1)->assertJsonPath('default',true)->json('confirmation');
        $foreign=DB::table('states')->where('project_id',$other)->value('id');
        $this->requestAs($owner,'POST',$path,['confirmation'=>$preview,'replacement'=>$foreign])->assertStatus(400);
        $this->requestAs($owner,'POST',$path,['confirmation'=>$preview,'replacement'=>$from['id']])->assertStatus(400);
        $this->requestAs($member,'POST',$path,['confirmation'=>$preview,'replacement'=>$done['id']])->assertForbidden();
        $this->requestAs($owner,'DELETE',$api.'states/'.$from['id'].'/')->assertStatus(409);
        $added=$this->requestAs($member,'POST',$api.'issues/',['name'=>'Meanwhile','state_id'=>$from['id']])->assertCreated()->json('id');
        $this->requestAs($owner,'POST',$path,['confirmation'=>$preview,'replacement'=>$done['id']])->assertStatus(409);
        $preview=$this->requestAs($owner,'GET',$path)->assertOk()->assertJsonPath('counts.active',2)->json('confirmation');
        $this->requestAs($owner,'POST',$path,['confirmation'=>$preview,'replacement'=>$done['id']])->assertNoContent();
        $this->requestAs($owner,'GET',$api.'states/'.$from['id'].'/')->assertNotFound();
        $this->requestAs($owner,'GET',$api.'states/'.$done['id'].'/')->assertOk()->assertJsonPath('default',true);
        foreach ([...$ids,$added] as $id) {
            $this->assertDatabaseHas('issues',['id'=>$id,'state_id'=>$done['id']]);
            $this->assertNotNull(DB::table('issues')->where('id',$id)->value('completed_at'));
            $this->assertDatabaseHas('issue_activities',['issue_id'=>$id,'field'=>'state','old_value'=>$from['name'],'new_identifier'=>$done['id']]);
        }
        $this->assertDatabaseHas('draft_issues',['id'=>$draft,'state_id'=>$done['id']]);
        $this->requestAs($member,'GET',$api.'issues/?state='.$done['id'])->assertOk()->assertJsonCount(2,'results');
        $this->requestAs($owner,'POST',$path,['confirmation'=>$preview,'replacement'=>$done['id']])->assertNotFound();
    }
}
