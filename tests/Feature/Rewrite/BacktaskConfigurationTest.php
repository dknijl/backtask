<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class BacktaskConfigurationTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_settings_only_preview_apply_digest_rollback_clone_sample_and_flags(): void
    {
        $owner=$this->actor('manager@example.test');
        $member=$this->actor('member@example.test');
        $ws=$this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'team','name'=>'制作'])->json('id');
        $send=fn($method,$path,$data=[],$who=null)=>$this->requestAs($who??$owner,$method,'/api/workspaces/team/'.$path,$data);
        $send('PATCH','backtask-mode/',['enabled'=>true])->assertOk();
        $id=$send('POST','projects/',['name'=>'元','identifier'=>'ONE','backtask_template'=>'sample'])->assertCreated()->json('id');
        $p='projects/'.$id.'/';$api=$p.'backtask-attributes/';$config=$api.'configuration/';
        $this->assertSame(2,DB::table('issues')->where('project_id',$id)->count());
        Workspaces::addMember($ws,$member[0],15,$owner[0]);Projects::addMember($ws,$id,$member[0],15,$owner[0]);
        $send('GET',$config,[],$member)->assertForbidden();
        $send('PATCH',$api.'display/',['gantt'=>false],$member)->assertForbidden();
        $original=$send('GET',$config)->assertOk()->json('settings');
        $this->assertArrayNotHasKey('issues',$original);
        $this->assertArrayNotHasKey('members',$original);
        $this->assertStringNotContainsString('チームの進め方を決める',json_encode($original,JSON_UNESCAPED_UNICODE));
        $incoming=['format'=>'backtask-project-1','display'=>['accent'=>'#2a705e','gantt'=>false,'shared_files'=>false,'parent_issues'=>false],
            'categories'=>[['name'=>'追加分類','position'=>3]],'project'=>['timezone'=>'Asia/Tokyo','page_view'=>true]];
        $preview=$send('POST',$config.'preview/',['settings'=>$incoming])->assertOk()->json();
        $this->assertNotEmpty($preview['changes']);
        $this->assertSame($original,$send('GET',$config)->json('settings'));
        $send('POST',$config.'apply/',['settings'=>$incoming,'confirmation'=>'stale'])->assertConflict();
        $backup=$send('POST',$config.'apply/',['settings'=>$incoming,'confirmation'=>$preview['confirmation']])->assertOk()->json('backup_id');
        $send('GET',$api.'display/')->assertJsonPath('accent','#2a705e')->assertJsonPath('gantt',false);
        $send('GET',$p.'shared-files/')->assertNotFound();
        $items=DB::table('issues')->where('project_id',$id)->pluck('id');
        $send('PATCH',$p.'issues/'.$items[0].'/', ['parent_id'=>$items[1]])->assertConflict()->assertJsonPath('error','parent_issues_disabled');
        $send('POST',$config.'apply/',['settings'=>$incoming,'confirmation'=>$preview['confirmation']])->assertConflict();
        $send('POST',$config.'restore/'.$backup.'/',[])->assertOk();
        $this->assertSame($original,$send('GET',$config)->json('settings'));
        $send('POST',$config.'restore/'.$backup.'/',[])->assertConflict();
        $cloned=$send('POST','projects/',['name'=>'設定複製','identifier'=>'COPY','backtask_template'=>'settings','source_project_id'=>$id])->assertCreated()->json('id');
        $this->assertSame(0,DB::table('issues')->where('project_id',$cloned)->count());
        $this->assertSame($original,$send('GET','projects/'.$cloned.'/backtask-attributes/configuration/')->json('settings'));
        $send('POST','projects/',['name'=>'越境','identifier'=>'NON','backtask_template'=>'settings','source_project_id'=>$id],$member)->assertForbidden();
        $this->assertFalse(DB::table('projects')->where('identifier','NON')->exists());
        $send('POST',$config.'preview/',['settings'=>['format'=>'backtask-project-1','issues'=>[]]])->assertUnprocessable();
        $send('POST',$config.'preview/',['settings'=>['format'=>'backtask-project-1','categories'=>[['name'=>'a'],['name'=>'A']]]])->assertConflict();
        $send('POST','projects/',['name'=>'失敗','identifier'=>'INVALID','backtask_template'=>'settings','settings'=>['format'=>'bad']])->assertUnprocessable();
        $this->assertFalse(DB::table('projects')->where('identifier','INVALID')->exists());
    }
}
