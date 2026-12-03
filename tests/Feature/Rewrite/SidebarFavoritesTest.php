<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class SidebarFavoritesTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_favorites_keep_member_scope_and_resolve_live_entity_data(): void
    {
        $owner = $this->actor('owner@example.test');
        $member = $this->actor('member@example.test');
        $ws = $this->requestAs($owner, 'POST','/api/workspaces/', ['name'=>'Team','slug'=>'team'])->assertCreated()->json('id');
        Workspaces::addMember($ws, $member[0], 15, $owner[0]);
        $base = '/api/workspaces/team/';
        $url = $base.'user-favorites/';
        $project = $this->requestAs($owner,'POST',$base.'projects/',['name'=>'Private','network'=>0,'identifier'=>'PR'])->assertCreated()->json('id');
        $data = ['entity_type'=>'project','entity_identifier'=>$project,'project_id'=>$project];
        $this->requestAs($member,'POST',$url,$data)->assertNotFound();
        $favorite = $this->requestAs($owner,'POST',$url,$data)->assertOk()->assertJsonPath('entity_data.name','Private')->json('id');
        $this->requestAs($owner,'POST',$url,$data)->assertJsonPath('id',$favorite);
        $this->requestAs($owner,'GET',$url)->assertOk()->assertJsonCount(1)->assertJsonPath('0.project_id',$project);
        $this->requestAs($member,'GET',$url)->assertOk()->assertExactJson([]);
        $this->requestAs($member,'DELETE',$url.$favorite.'/')->assertNotFound();
        $folder = $this->requestAs($owner,'POST',$url,['entity_type'=>'folder','is_folder'=>true,'name'=>'Design'])->assertOk()->json('id');
        $this->requestAs($owner,'PATCH',$url.$favorite.'/', ['parent'=>$folder])->assertOk();
        $this->requestAs($owner,'GET',$url)->assertJsonCount(1)->assertJsonPath('0.is_folder',true);
        $this->requestAs($owner,'GET',$url.$folder.'/group/')->assertJsonPath('0.id',$favorite);
        $this->requestAs($member,'GET',$url.$folder.'/group/')->assertNotFound();
        $view = $this->requestAs($member,'POST',$base.'views/', ['name'=>'Private', 'access'=>0])->assertCreated()->json('id');
        $this->requestAs($owner,'POST',$url,['entity_type'=>'view','entity_identifier'=>$view])->assertNotFound();
        $this->requestAs($member,'PATCH',$base.'views/'.$view.'/', ['access'=>1])->assertOk();
        $this->requestAs($owner,'POST',$url,['entity_type'=>'view','entity_identifier'=>$view])->assertOk();
        $this->requestAs($member,'PATCH',$base.'views/'.$view.'/', ['access'=>0])->assertOk();
        $this->requestAs($owner,'GET',$url)->assertJsonCount(1)->assertJsonMissing(['entity_identifier'=>$view]);
        DB::table('project_members')->where('member_id',$owner[0])->update(['is_active'=>false]);
        $this->requestAs($owner,'GET',$url.$folder.'/group/')->assertExactJson([]);
        $this->requestAs($owner,'DELETE',$url.$folder.'/')->assertNoContent();
        $this->assertDatabaseMissing('user_favorites',['id'=>$favorite]);
    }
}
