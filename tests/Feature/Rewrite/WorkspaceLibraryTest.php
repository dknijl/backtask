<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class WorkspaceLibraryTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_every_count_visit_and_search_rechecks_access_and_paginates():void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done'=>true]);
        $session=$this->loginFixtureAccount('owner@example.test');
        $actor=DB::table('users')->where('email','owner@example.test')->value('id');
        $project='00000000-0000-0000-0000-000000000014';
        $workspace=DB::table('projects')->where('id',$project)->value('workspace_id');
        $this->assertDatabaseMissing('backtask_workspace_modes',['workspace_id'=>$workspace]);
        DB::table('projects')->where('id',$project)->update(['page_view'=>true]);
        $base='/api/workspaces/rewrite-fixture/';
        $call=function(string $path,string $method='GET',array $body=[]) use ($session,$base){
            $this->refreshApplication();
            return $this->call($method,$base.$path,$body,$session[0],[],['HTTP_X_CSRFTOKEN'=>$session[1],'HTTP_ACCEPT'=>'application/json']);
        };
        $wiki='projects/'.$project.'/wiki/';
        $id=$call($wiki,'POST',['title'=>'ガイド','body'=>str_repeat('ガイド',80).'デザイン資料'])->assertCreated()->json('id');
        $call($wiki.$id.'/')->assertOk();
        $call($wiki.$id.'/preferences/','PUT',['starred'=>true,'watching'=>true])->assertOk();
        $list='backtask-library/';
        $call($list.'search/')->assertOk()->assertJsonPath('workspaces.0.slug','rewrite-fixture');
        foreach (['recent','favorites','watching'] as $section) $call($list.$section.'/?kind=wiki')->assertOk()->assertJsonPath('total',1)->assertJsonPath('results.0.id',$id);
        $match=$call($list.'search/?q='.rawurlencode('でざいん'))->assertOk()->assertJsonPath('results.0.title','ガイド');
        $this->assertStringContainsString('デザイン資料',$match->json('results.0.snippet'));
        $call($list.'search/?per_page=1&page=2')->assertOk()->assertJsonCount(1,'results')->assertJsonPath('page',2);
        $call($list.'gantt/?project='.$project)->assertOk()->assertJsonPath('results.0.kind','issue');
        \App\Backtask\ProjectDisplay::save($project,['gantt'=>false,'shared_files'=>false]);
        $call($list.'gantt/')->assertOk()->assertJsonPath('total',0)->assertJsonCount(0,'projects');
        $call($list.'gantt/?project='.$project)->assertNotFound();
        \App\Backtask\ProjectDisplay::save($project,['gantt'=>true,'shared_files'=>true]);
        $other=DB::table('users')->where('email','guest@example.test')->value('id');
        DB::table('backtask_wiki_pages')->where('id',$id)->update(['visibility'=>'private','created_by'=>$other]);
        foreach (['recent','favorites','watching','search'] as $section) $call($list.$section.'/?kind=wiki')->assertOk()->assertJsonPath('total',0);
        $call($wiki.$id.'/')->assertNotFound();
        DB::table('project_members')->where('project_id',$project)->where('member_id',$actor)->update(['is_active'=>false]);
        foreach (['search','recent','favorites','watching','gantt'] as $section) $call($list.$section.'/')->assertOk()->assertJsonPath('total',0)->assertJsonCount(0,'projects');
        $call($list.'gantt/?project='.$project)->assertNotFound();
        $call('backtask-mode/','PATCH',['enabled'=>false])->assertOk();
        $call($list.'search/')->assertNotFound();
    }
}
