<?php
namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use App\Workspaces\Projects;
use Illuminate\Support\Facades\DB;

final class ReferenceMemberOperationsTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_reference_workspace_page_and_estimate_operations_check_current_membership():void
    {
        $owner=$this->actor('original-owner@example.test');$member=$this->actor('original-member@example.test');
        $this->requestAs($owner,'GET','/api/workspace-slug-check/?slug=original-team')->assertJsonPath('status',true);
        $base='/api/workspaces/original-team/';
        $workspace=$this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'original-team','name'=>'Original'])->json('id');
        $this->requestAs($owner,'GET','/api/workspace-slug-check/?slug=original-team')->assertJsonPath('status',false);
        $this->requestAs($owner,'PUT',$base,['name'=>'Team moved'])->assertOk()->assertJsonPath('name','Team moved');
        $project=$this->requestAs($owner,'POST',$base.'projects/',['name'=>'P','identifier'=>'PRO','page_view'=>true])->json('id');
        Workspaces::addMember($workspace,$member[0],15,$owner[0]);Projects::addMember($workspace,$project,$member[0],15,$owner[0]);
        $membership=DB::table('workspace_members')->where('workspace_id',$workspace)->where('member_id',$member[0])->value('id');
        $this->requestAs($member,'GET',$base.'members/'.$membership.'/')->assertOk()->assertJsonPath('member.id',$member[0]);
        $this->requestAs($member,'PUT',$base,['name'=>'Unauthorized'])->assertForbidden();
        $api=$base.'projects/'.$project.'/';
        $public=$this->requestAs($owner,'POST',$api.'pages/',['name'=>'Visible','access'=>0])->assertCreated()->json('id');
        $private=$this->requestAs($owner,'POST',$api.'pages/',['name'=>'Private','access'=>1])->assertCreated()->json('id');
        $this->requestAs($member,'GET',$api.'pages-summary/')->assertJsonPath('public_pages',1)->assertJsonPath('private_pages',0);
        $this->requestAs($member,'GET',$base.'pages/'.$private.'/live-access/?action=view')->assertNotFound();
        $this->requestAs($member,'GET',$base.'pages/'.$public.'/live-access/?action=edit')->assertJsonPath('project_id',$project);
        $this->requestAs($member,'POST',$api.'favorite-pages/'.$public.'/')->assertNoContent();
        $this->requestAs($member,'GET',$api.'pages/'.$public.'/')->assertJsonPath('is_favorite',true);
        $this->requestAs($member,'DELETE',$api.'favorite-pages/'.$public.'/')->assertNoContent();
        $this->requestAs($member,'GET',$api.'pages/'.$public.'/')->assertJsonPath('is_favorite',false);
        $estimate=$this->requestAs($owner,'POST',$api.'estimates/',['estimate'=>['name'=>'Days','type'=>'points'],'estimate_points'=>[['key'=>0,'value'=>'1']]])->assertOk()->json('id');
        $points=$api.'estimates/'.$estimate.'/estimate-points/';
        $point=$this->requestAs($member,'POST',$points,['key'=>1,'value'=>'2'])->assertOk()->json('id');
        $this->requestAs($owner,'PATCH',$points.$point.'/', ['value'=>'3'])->assertOk()->assertJsonPath('value','3');
        $this->requestAs($owner,'DELETE',$points.$point.'/')->assertOk();
        DB::table('workspace_members')->where('id',$membership)->update(['is_active'=>false]);
        $this->requestAs($member,'GET',$base.'pages/'.$public.'/live-access/?action=view')->assertNotFound();
    }
}
