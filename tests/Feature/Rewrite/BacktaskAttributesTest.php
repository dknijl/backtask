<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Support\Facades\DB;

final class BacktaskAttributesTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_project_catalog_template_two_milestone_roles_and_dependencies(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done'=>true]);
        DB::table('users')->where('email','guest@example.test')->update(['password'=>DjangoPassword::encode('synthetic-fixture-password')]);
        $project='00000000-0000-0000-0000-000000000014';
        $workspace=DB::table('projects')->where('id',$project)->value('workspace_id');
        $owner=$this->loginFixtureAccount('owner@example.test');
        $guest=$this->loginFixtureAccount('guest@example.test');
        $base='/api/workspaces/rewrite-fixture/projects/'.$project.'/';
        $catalog=$base.'backtask-attributes/';
        $drafts='/api/workspaces/rewrite-fixture/draft-issues/';
        $issues=$base.'issues/';
        $send=function($method,$url,$data=[],$account=null) use($owner) {
            $this->refreshApplication();
            [$cookies,$csrf]=$account??$owner;
            return $this->call($method,$url,$data,$cookies,[],['HTTP_X_CSRFTOKEN'=>$csrf,'HTTP_ACCEPT'=>'application/json']);
        };
        $send('PATCH','/api/workspaces/rewrite-fixture/backtask-mode/', ['enabled'=>false])->assertOk();
        $send('GET',$catalog)->assertNotFound();
        $send('PATCH','/api/workspaces/rewrite-fixture/backtask-mode/', ['enabled'=>true])->assertOk();
        $send('GET',$catalog,[],$guest)->assertOk()->assertJsonPath('may_manage',false);
        $send('POST',$catalog.'types/',['name'=>'無許可'],$guest)->assertForbidden();
        $type=$send('POST',$catalog.'types/',['name'=>'障害','color'=>'#AA2010','title_template'=>'障害報告','body_template'=>"現象\n対応"])->assertCreated()->json('id');
        $second=$send('POST',$catalog.'types/',['name'=>'改善','position'=>1])->assertCreated()->json('id');
        $send('PATCH',$catalog.'types/'.$type.'/', ['name'=>'障害報告書','position'=>5])->assertOk()->assertJsonPath('name','障害報告書');
        $send('GET',$catalog.'types/')->assertOk()->assertJsonPath('items.0.id',$second);
        $a=$send('POST',$catalog.'categories/',['name'=>'Web'])->assertCreated()->json('id');
        $b=$send('POST',$catalog.'categories/',['name'=>'API'])->assertCreated()->json('id');
        $release=$send('POST',$catalog.'versions/',['name'=>'次版','description'=>'月次版','start_date'=>'2026-12-01','due_date'=>'2026-12-20'])->assertCreated()->json('id');
        $send('PATCH',$catalog.'versions/'.$release.'/', ['due_date'=>'2026-11-01'])->assertUnprocessable();
        $item=$send('POST',$issues,['type_id'=>$type,'category_ids'=>[$a,$b],'version_ids'=>[$release],'milestone_ids'=>[$release]])
            ->assertCreated()->assertJsonPath('type_id',$type)->assertJsonPath('name','障害報告')->assertJsonCount(2,'category_ids')->json();
        $this->assertStringContainsString('現象',$item['description_html']);
        $id=$item['id'];
        $send('GET',$issues.$id.'/')->assertOk()->assertJsonPath('milestone_ids.0',$release)->assertJsonPath('version_ids.0',$release);
        $send('GET',$issues.'?category_ids='.$a.'&milestone_ids='.$release.'&type_ids='.$type)->assertOk()->assertJsonCount(1,'results');
        $send('GET',$issues.'?type_ids='.$second)->assertOk()->assertJsonMissing(['id'=>$id]);
        $send('GET',$catalog.'versions/')->assertOk()->assertJsonPath('items.0.progress.total',1)->assertJsonPath('items.0.progress.completed',0);
        $send('GET',$catalog.'versions/',[],$guest)->assertOk()->assertJsonPath('items.0.progress.total',0);
        $send('PATCH',$issues.$id.'/', ['state_id'=>'00000000-0000-0000-0000-000000000016'])->assertNoContent();
        $send('GET',$catalog.'versions/')->assertJsonPath('items.0.progress.completed',1);
        foreach (['categories/'.$a,'versions/'.$release,'types/'.$type] as $name) $send('DELETE',$catalog.$name.'/')->assertConflict()->assertJsonPath('error','attribute_in_use');
        $other=$send('POST','/api/workspaces/rewrite-fixture/projects/', ['name'=>'他チーム','identifier'=>'OTH'])->assertCreated()->json('id');
        $otherCatalog='/api/workspaces/rewrite-fixture/projects/'.$other.'/backtask-attributes/';
        $foreign=$send('POST',$otherCatalog.'categories/', ['name'=>'他プロジェクト分類'])->assertCreated()->json('id');
        $foreignType=$send('POST',$otherCatalog.'types/', ['name'=>'限定種別'])->assertCreated()->json('id');
        $send('PATCH',$catalog.'categories/'.$foreign.'/', ['name'=>'越境改名'])->assertNotFound();
        $send('GET',$issues.'?category_ids='.$foreign)->assertOk()->assertJsonCount(0,'results');
        $send('PATCH',$issues.$id.'/', ['type_id'=>$foreignType])->assertBadRequest();
        $send('PATCH',$issues.$id.'/', ['name'=>'取り消す','category_ids'=>[$foreign]])->assertBadRequest();
        $send('GET',$issues.$id.'/')->assertOk()->assertJsonPath('name','障害報告');
        $send('PATCH',$issues.$id.'/', ['type_id'=>$foreign])->assertBadRequest();
        $send('PATCH',$catalog.'versions/'.$release.'/', ['archived'=>true])->assertOk();
        $send('POST',$issues,['name'=>'選択不可','version_ids'=>[$release]])->assertBadRequest();
        $send('PATCH',$issues.$id.'/', ['version_ids'=>[$release],'name'=>'継続'])->assertNoContent();
        $send('PATCH',$issues.$id.'/', ['category_ids'=>[],'version_ids'=>[],'milestone_ids'=>[],'type_id'=>$second])->assertNoContent();
        $draft=$send('POST',$drafts,['name'=>'下書き','project_id'=>$project,'type_id'=>$type,'category_ids'=>[$a,$b]])->assertCreated()->assertJsonCount(2,'category_ids')->json('id');
        $send('DELETE',$catalog.'categories/'.$a.'/')->assertConflict();
        $published=$send('POST','/api/workspaces/rewrite-fixture/draft-to-issue/'.$draft.'/',[])->assertCreated()->assertJsonCount(2,'category_ids')->json('id');
        $send('DELETE',$issues.$published.'/')->assertNoContent();
        $send('DELETE',$catalog.'types/'.$type.'/')->assertNoContent();
        $send('DELETE',$catalog.'categories/'.$a.'/')->assertNoContent();
        $send('DELETE',$catalog.'versions/'.$release.'/')->assertNoContent();
        $send('GET',$catalog.'versions/')->assertOk()->assertJsonCount(0,'items');
        $send('DELETE',$catalog.'categories/'.$b.'/',[],$guest)->assertForbidden();
        DB::table('workspace_members')->where('member_id',DB::table('users')->where('email','guest@example.test')->value('id'))->update(['is_active'=>false]);
        $send('GET',$catalog,[],$guest)->assertForbidden();
    }
}
