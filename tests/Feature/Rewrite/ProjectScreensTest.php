<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class ProjectScreensTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_team_settings_intake_and_estimates_use_current_membership(): void
    {
        $owner = $this->actor('screen-owner@example.test');
        $member = $this->actor('screen-member@example.test');
        $guest = $this->actor('screen-guest@example.test');
        $other = $this->actor('screen-outsider@example.test');
        $workspace = $this->requestAs($owner, 'POST','/api/workspaces/',['name'=>'Team','slug'=>'team'])->assertCreated()->json('id');
        $id = $this->requestAs($owner,'POST','/api/workspaces/team/projects/',['name'=>'Design','identifier'=>'UI','intake_view'=>true,'cycle_view'=>true])->assertCreated()->json('id');
        foreach ([[$member,15],[$guest,5]] as [$actor,$role]) {
            Workspaces::addMember($workspace,$actor[0],$role,$owner[0]);
            Projects::addMember($workspace,$id,$actor[0],$role,$owner[0]);
        }
        $api = '/api/workspaces/team/projects/'.$id.'/';
        $ui = '/team/settings/projects/'.$id.'/';
        foreach (['','members/','states/','labels/','estimates/','automations/','features/cycles/','features/modules/','features/views/','features/pages/','features/intake/'] as $section) {
            $this->requestAs($owner,'GET',$ui.$section)->assertOk();
        }
        $this->requestAs($member,'GET',$ui.'features/cycles/')->assertForbidden();
        $this->requestAs($other,'GET',$ui)->assertForbidden();
        foreach (['', 'members/', 'exports/', 'billing/', 'webhooks/'] as $section) {
            $this->requestAs($guest, 'GET', '/team/settings/'.$section)->assertForbidden();
        }
        $this->requestAs($member, 'GET', '/team/settings/')->assertOk();
        $estimate=['estimate'=>['name'=>'Story points','type'=>'points'],'estimate_points'=>[['key'=>1,'value'=>'1'],['key'=>2,'value'=>'2']]];
        $this->requestAs($member,'POST',$api.'estimates/',$estimate)->assertForbidden();
        $system=$this->requestAs($owner,'POST',$api.'estimates/',$estimate)->assertOk()->assertJsonCount(2,'points')->json('id');
        $this->requestAs($owner,'PATCH',$api,['estimate'=>$system])->assertOk();
        $this->requestAs($member,'GET',$api.'project-estimates/')->assertOk()->assertJsonCount(2);
        $entry=$this->requestAs($guest,'POST',$api.'intake-issues/',['issue'=>['name'=>'Guest request']])->assertOk()->json('issue.id');
        $this->requestAs($other,'GET',$api.'intake-issues/')->assertForbidden();
        $this->requestAs($guest,'GET',$api.'intake-state/')->assertOk()->assertJsonPath('group','triage');
        $this->requestAs($guest,'GET',$api.'inbox-issues/')->assertJsonPath('results.0.issue.id',$entry);
        $this->requestAs($member,'DELETE',$api.'inbox-issues/'.$entry.'/')->assertForbidden();
        $this->requestAs($guest,'GET',$api.'intake-issues/')->assertJsonPath('results.0.issue.id',$entry);
        $endpoint = $api.'inbox-issues/'.$entry.'/';
        $this->requestAs($guest, 'PATCH', $endpoint, ['issue'=>['name'=>'Updated request', 'description_html'=>'<p>More detail</p>']])
            ->assertOk()->assertJsonPath('issue.name', 'Updated request')->assertJsonPath('issue.description_html', '<p>More detail</p>');
        $this->requestAs($member, 'PATCH', $endpoint, ['issue'=>['name'=>'Another title']])->assertForbidden();
        $this->requestAs($guest, 'PATCH', $endpoint, ['status'=>1,'issue'=>['name'=>'Should roll back']])->assertForbidden();
        $this->requestAs($owner, 'PATCH', $endpoint, ['issue'=>['priority'=>'high']])->assertOk()->assertJsonPath('issue.priority','high');
        $this->requestAs($guest, 'GET', $api.'inbox-issues/?status=null&priority=high')->assertOk()->assertJsonPath('results.0.issue.name','Updated request');
        $this->requestAs($guest, 'GET', $api.'inbox-issues/?status=-2,0&priority=low')->assertOk()->assertJsonCount(0,'results');
        $reactions = $api.'issues/'.$entry.'/reactions/';
        $this->requestAs($guest, 'POST', $reactions, ['reaction'=>'128077'])->assertCreated()->assertJsonPath('mine',true);
        $this->requestAs($guest, 'POST', $reactions, ['reaction'=>'128077'])->assertCreated();
        $this->requestAs($member, 'GET', $reactions)->assertOk()->assertJsonCount(1)->assertJsonPath('0.mine',false);
        $this->requestAs($other, 'GET', $reactions)->assertForbidden();
        $this->requestAs($owner, 'DELETE', $reactions.'128077/')->assertNotFound();
        $this->requestAs($guest, 'DELETE', $reactions.'128077/')->assertNoContent();
        $this->requestAs($owner, 'GET', $reactions)->assertJsonCount(0);
        $this->requestAs($guest, 'GET', $api.'intake-work-items/'.$entry.'/description-versions/')->assertOk();
        $files='/api/assets/v2/workspaces/team/projects/'.$id.'/issues/'.$entry.'/attachments/';
        $this->requestAs($guest, 'GET', $files)->assertOk()->assertJsonCount(0);
        $comment = $this->requestAs($guest, 'POST', $api.'issues/'.$entry.'/comments/', ['comment_html'=>'<p>Submitted</p>'])
            ->assertCreated()->json('id');
        $this->requestAs($owner, 'POST', $api.'comments/'.$comment.'/reactions/', ['reaction'=>'127881'])->assertCreated();
        $this->requestAs($guest, 'GET', $api.'comments/'.$comment.'/reactions/')->assertJsonPath('0.reaction','127881');
        $this->requestAs($owner,'GET',$api.'issues/'.$entry.'/history/')->assertOk();
        $private = $this->requestAs($owner, 'POST', $api.'inbox-issues/', ['issue'=>['name'=>'Private intake']])->assertOk()->json('issue.id');
        $this->requestAs($guest, 'GET', $api.'issues/'.$private.'/reactions/')->assertNotFound();
        $this->requestAs($guest, 'GET', $api.'intake-work-items/'.$private.'/description-versions/')->assertNotFound();
        $this->requestAs($guest,'PATCH',$api.'intake-issues/'.$entry.'/', ['status'=>1])->assertForbidden();
        $this->requestAs($owner,'PATCH',$api.'intake-issues/'.$entry.'/', ['status'=>1])->assertOk();
        $this->requestAs($member,'GET',$api.'issues/'.$entry.'/')->assertOk();
        $this->requestAs($guest,'DELETE',$api.'inbox-issues/'.$entry.'/')->assertNoContent();
        $this->requestAs($member,'GET',$api.'issues/'.$entry.'/')->assertOk();
        DB::table('project_members')->where('member_id',$member[0])->where('project_id',$id)->update(['is_active'=>false]);
        $this->requestAs($member,'GET',$api.'project-estimates/')->assertForbidden();
        $this->requestAs($member,'GET',$ui)->assertForbidden();
    }

    public function test_leaving_a_team_revokes_project_access_and_protects_the_last_administrators(): void
    {
        $owner=$this->actor('leave-owner@example.test');
        $member=$this->actor('leave-member@example.test');
        $workspace=$this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Leaving','slug'=>'leaving'])->json('id');
        $base='/api/workspaces/leaving/';
        $project=$this->requestAs($owner,'POST',$base.'projects/',['name'=>'Only admin','identifier'=>'ONE'])->json('id');
        $this->requestAs($owner,'POST',$base.'members/leave/')->assertStatus(400)->assertJsonPath('code','last_workspace_admin');
        Workspaces::addMember($workspace,$member[0],20,$owner[0]);
        $this->requestAs($owner,'POST',$base.'members/leave/')->assertStatus(400)->assertJsonPath('code','last_project_admin');
        Projects::addMember($workspace,$project,$member[0],20,$owner[0]);
        $this->requestAs($owner,'PATCH','/api/users/me/profile/',['last_workspace_id'=>$workspace])->assertSuccessful();
        $this->requestAs($owner,'POST',$base.'members/leave/')->assertNoContent();
        $this->requestAs($owner,'GET',$base.'projects/'.$project.'/issues/')->assertForbidden();
        $this->requestAs($owner,'GET',$base.'members/')->assertForbidden();
        $this->requestAs($member,'GET',$base.'projects/'.$project.'/issues/')->assertOk();
        $this->assertNull(DB::table('profiles')->where('user_id',$owner[0])->value('last_workspace_id'));
    }

    public function test_home_follows_onboarding_and_last_authorized_workspace(): void
    {
        $this->getJson('/')->assertOk()->assertJsonPath('status', 'OK');
        $actor = $this->actor('home@example.test');
        $this->requestAs($actor, 'GET', '/')->assertRedirect('/onboarding/');
        $this->requestAs($actor, 'PATCH', '/api/users/me/onboard/', ['is_onboarded' => true])->assertSuccessful();
        $this->requestAs($actor, 'GET', '/')->assertRedirect('/create-workspace/');
        $id = $this->requestAs($actor, 'POST', '/api/workspaces/', ['name' => 'Home team', 'slug' => 'home-team'])->assertCreated()->json('id');
        $this->requestAs($actor, 'GET', '/')->assertRedirect('/home-team/');
        $this->requestAs($actor, 'GET', '/?view=workspaces')->assertOk()->assertViewHas('boot', fn ($boot) => $boot['screen'] === 'workspaces');
        $this->requestAs($actor, 'PATCH', '/api/users/me/profile/', ['last_workspace_id' => $id])->assertOk();
        $this->requestAs($actor, 'GET', '/?next_path=/settings/profile')->assertRedirect('/settings/profile');
    }

    public function test_removing_team_resources_requires_admin_and_clears_last_workspace(): void
    {
        $owner = $this->actor('delete-team@example.test');
        $member = $this->actor('team-member@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name' => 'Archive', 'slug' => 'archive-team'])->assertCreated()->json('id');
        $base = '/api/workspaces/archive-team/';
        Workspaces::addMember($workspace, $member[0], 15, $owner[0]);
        $id = $this->requestAs($owner, 'POST', $base.'projects/', ['name' => 'Project', 'identifier' => 'TEST'])->assertCreated()->json('id');
        Projects::addMember($workspace, $id, $member[0], 15, $owner[0]);
        $this->requestAs($member, 'DELETE', $base.'projects/'.$id.'/')->assertForbidden();
        $this->requestAs($member, 'DELETE', $base)->assertForbidden();
        $this->requestAs($owner, 'DELETE', $base.'projects/'.$id.'/')->assertNoContent();
        $this->requestAs($member, 'GET', $base.'projects/')->assertJsonCount(0);
        $this->requestAs($owner, 'PATCH', '/api/users/me/profile/', ['last_workspace_id' => $workspace])->assertOk();
        $this->requestAs($owner, 'DELETE', $base)->assertNoContent();
        $this->requestAs($owner, 'GET', '/api/users/me/workspaces/')->assertJsonCount(0);
        $this->assertNull(DB::table('profiles')->where('user_id', $owner[0])->value('last_workspace_id'));
    }
}
