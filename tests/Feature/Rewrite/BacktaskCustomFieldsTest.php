<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class BacktaskCustomFieldsTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_typed_fields_required_by_type_edit_preservation_cross_project_copy_and_guest_boundary(): void
    {
        $owner=$this->actor('lead@example.test');
        $member=$this->actor('editor@example.test');
        $workspace=$this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'team','name'=>'Team'])->json('id');
        $base='/api/workspaces/team/';
        $send=fn($method,$path,$data=[],$who=null)=>$this->requestAs($who??$owner,$method,$base.$path,$data);
        $send('PATCH','backtask-mode/',['enabled'=>true])->assertOk();
        $one=$send('POST','projects/',['name'=>'One','identifier'=>'ONE'])->assertCreated()->json('id');
        $two=$send('POST','projects/',['name'=>'Two','identifier'=>'TWO'])->assertCreated()->json('id');
        Workspaces::addMember($workspace,$member[0],15,$owner[0]);
        Projects::addMember($workspace,$one,$member[0],15,$owner[0]);
        $p='projects/'.$one.'/';$q='projects/'.$two.'/';
        $defs='backtask-attributes/custom-fields/';
        $type=$send('POST',$p.'backtask-attributes/types/',['name'=>'障害'])->assertCreated()->json('id');
        $other=$send('POST',$p.'backtask-attributes/types/',['name'=>'調査'])->assertCreated()->json('id');
        $issue=$send('POST',$p.'issues/',['name'=>'既存課題','type_id'=>$type])->assertCreated()->json('id');
        $create=fn($args)=>$send('POST',$p.$defs,$args)->assertCreated()->json('id');
        $text=$create(['name'=>'受付番号','kind'=>'text','type_ids'=>[$type],'required'=>true]);
        $date=$create(['name'=>'納品日','kind'=>'date']);
        $number=$create(['name'=>'工数','kind'=>'number']);
        $tags=$create(['name'=>'利用環境','kind'=>'checkbox','options'=>['東京','大阪']]);
        $single=$create(['name'=>'対象','kind'=>'select','options'=>['個人','組織']]);
        $send('PATCH',$p.'issues/'.$issue.'/', ['name'=>'既存の編集'])->assertNoContent();
        $send('POST',$p.'issues/', ['name'=>'必須空欄','type_id'=>$type])->assertUnprocessable()->assertJsonPath('error','required_custom_field');
        $send('POST',$p.'issues/', ['name'=>'適用外','type_id'=>$other,'custom_fields'=>[$text=>'番号']])->assertUnprocessable();
        $item=$send('POST',$p.'issues/', ['name'=>'作業','type_id'=>$type,'custom_fields'=>[$text=>'A01',$date=>'2026-12-12',$number=>2.5,$tags=>['東京','大阪'],$single=>'組織']],$member)
            ->assertCreated()->assertJsonPath('custom_fields.'.$text,'A01')->assertJsonPath('custom_fields.'.$number,2.5)->json('id');
        $send('PATCH',$p.'issues/'.$item.'/', ['custom_fields'=>[$tags=>['不存在']]],$member)->assertUnprocessable();
        $send('PATCH',$p.'issues/'.$item.'/', ['custom_fields'=>[$date=>'2026-02-30']],$member)->assertUnprocessable();
        $send('PATCH',$p.'issues/'.$item.'/', ['custom_fields'=>[$number=>'変数']],$member)->assertUnprocessable();
        $send('PATCH',$p.$defs.$tags.'/', ['options'=>['東京']])->assertConflict();
        $send('PATCH',$p.$defs.$number.'/', ['kind'=>'paragraph'])->assertConflict();
        $send('DELETE',$p.$defs.$single.'/')->assertConflict();
        $send('POST',$p.$defs,['name'=>'管理者専用','kind'=>'text'],$member)->assertForbidden();
        $send('DELETE',$p.'backtask-attributes/types/'.$type.'/')->assertConflict();
        $copy=['source_project_id'=>$one,'source_field_id'=>$text];
        $send('POST',$q.$defs,$copy)->assertConflict()->assertJsonPath('error','map_issue_types');
        $newType=$send('POST',$q.'backtask-attributes/types/',['name'=>'障害'])->assertCreated()->json('id');
        $copied=$send('POST',$q.$defs,$copy)->assertCreated()->assertJsonPath('type_ids.0',$newType)->json('id');
        $this->assertNotSame($copied,$text);
        $this->assertSame(0,DB::table('backtask_custom_issue_values')->where('field_id',$copied)->count());
        $send('POST',$q.$defs,$copy,$member)->assertForbidden();
        $draft=$send('POST','draft-issues/',['project_id'=>$one,'name'=>'下書き','type_id'=>$type,'custom_fields'=>[$text=>'下書き番号',$date=>'2026-12-12']])->assertCreated()->json('id');
        $send('POST','draft-to-issue/'.$draft.'/',[])->assertCreated()->assertJsonPath('custom_fields.'.$text,'下書き番号');
        $send('PATCH',$p.'issues/'.$item.'/', ['custom_fields'=>[$single=>null]])->assertNoContent();
        $send('DELETE',$p.$defs.$single.'/')->assertNoContent();
    }
}
