<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use App\Workspaces\Projects;
use Illuminate\Support\Facades\DB;

final class BacktaskIssueBatchTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_preview_apply_and_retry_rows_preserve_permissions_and_prevent_duplicate_writes(): void
    {
        $owner=$this->actor('batch-owner@example.test');$member=$this->actor('batch-member@example.test');
        $workspace=$this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Batch','slug'=>'batch'])->json('id');
        $root='/api/workspaces/batch/';
        $this->requestAs($owner,'PATCH',$root.'backtask-mode/',['enabled'=>true])->assertOk();
        $id=$this->requestAs($owner,'POST',$root.'projects/',['name'=>'Ops','identifier'=>'OPS'])->json('id');
        Workspaces::addMember($workspace,$member[0],15,$owner[0]);Projects::addMember($workspace,$id,$member[0],15,$owner[0]);
        $api=$root.'projects/'.$id.'/';$base=$api.'issue-batches/';
        $preview=$this->requestAs($owner,'POST',$base,['kind'=>'import','rows'=>[['name'=>'公開テスト'],['name'=>''],['name'=>'公開テスト']]])->assertOk()
            ->assertJsonPath('rows.0.status','ready')->assertJsonPath('rows.1.status','failed')->assertJsonPath('rows.2.error','duplicate_row')->json('id');
        $this->requestAs($owner,'GET',$api.'issues/')->assertJsonCount(0,'results');
        $apply=$base.$preview.'/apply/';
        $this->requestAs($member,'POST',$apply)->assertNotFound();
        $first=$this->requestAs($owner,'POST',$apply)->assertOk()->assertJsonPath('rows.0.status','applied')->json('rows.0.issue_id');
        $this->requestAs($owner,'POST',$apply,['corrections'=>[2=>['name'=>'公開修正版'],3=>['name'=>'公開テスト']]])->assertOk()->assertJsonPath('rows.1.status','applied')->assertJsonPath('rows.2.status','failed');
        $this->requestAs($owner,'POST',$apply)->assertOk()->assertJsonPath('rows.0.issue_id',$first);
        $this->requestAs($owner,'GET',$api.'issues/')->assertJsonCount(2,'results');
        $bulk=$this->requestAs($owner,'POST',$base,['kind'=>'update','all_matching'=>true,'filters'=>['keyword'=>'テスト'],'changes'=>['priority'=>'high']])->assertOk()->assertJsonCount(1,'rows')->json('id');
        $this->requestAs($owner,'PATCH',$api.'issues/'.$first.'/', ['priority'=>'low'])->assertNoContent();
        $this->requestAs($owner,'POST',$base.$bulk.'/apply/')->assertOk()->assertJsonPath('rows.0.error','version_conflict');
        $this->requestAs($owner,'GET',$api.'issues/'.$first.'/')->assertJsonPath('priority','low');
        $bulk=$this->requestAs($owner,'POST',$base,['kind'=>'update','ids'=>[$first],'changes'=>['priority'=>'urgent']])->assertOk()->json('id');
        $this->requestAs($owner,'POST',$base.$bulk.'/apply/')->assertOk()->assertJsonPath('rows.0.status','applied');
        $this->requestAs($owner,'GET',$api.'issues/'.$first.'/')->assertJsonPath('priority','urgent');
        DB::table('project_members')->where('project_id',$id)->where('member_id',$owner[0])->update(['is_active'=>false]);
        $this->requestAs($owner,'GET',$base.$preview.'/')->assertForbidden();
    }
}
