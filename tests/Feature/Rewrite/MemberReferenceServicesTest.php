<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class MemberReferenceServicesTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_legacy_issue_selection_bulk_dates_and_snapshot_reads_remain_in_one_project(): void
    {
        $owner = $this->actor('review-owner@example.test');
        $member = $this->actor('review-member@example.test');
        $guest = $this->actor('review-guest@example.test');
        $workspace = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Review','slug'=>'review'])->assertCreated()->json('id');
        $base = '/api/workspaces/review/projects/';
        $id = $this->requestAs($owner,'POST',$base,['name'=>'Project','identifier'=>'RV'])->assertCreated()->json('id');
        foreach ([[$member,15],[$guest,5]] as [$actor,$role]) {
            Workspaces::addMember($workspace,$actor[0],$role,$owner[0]);
            Projects::addMember($workspace,$id,$actor[0],$role,$owner[0]);
        }
        $p = $base.$id.'/';
        $issue = $this->requestAs($owner,'POST',$p.'issues/',['name'=>'Scope check'])->assertCreated()->json('id');
        $this->requestAs($owner,'GET',$p.'issues/list/?issues='.$issue)->assertOk()->assertJsonPath('0.id',$issue);
        $this->requestAs($guest,'GET',$p.'issues/list/?issues='.$issue)->assertOk()->assertJsonCount(0);
        $this->requestAs($member,'GET',$p.'issues-detail/')->assertOk()->assertJsonCount(1,'results');
        $this->requestAs($member,'GET',$p.'v2/issues/')->assertOk()->assertJsonCount(1,'results');
        $dates = ['updates'=>[['id'=>$issue,'start_date'=>'2026-11-01','target_date'=>'2026-11-15']]];
        $this->requestAs($guest,'POST',$p.'issue-dates/',$dates)->assertForbidden();
        $this->requestAs($member,'POST',$p.'issue-dates/',$dates)->assertOk();
        $this->requestAs($member,'POST',$p.'issue-dates/',['updates'=>[['id'=>$issue,'start_date'=>'2028-01-01']]])->assertStatus(400);
        $history = $p.'issues/'.$issue.'/versions/';
        $version = $this->requestAs($owner,'GET',$history)->assertOk()->assertJsonCount(2,'results')->json('results.0.id');
        $this->requestAs($member,'GET',$history.$version.'/')->assertOk()->assertJsonPath('start_date','2026-11-01')->assertJsonPath('owned_by',$member[0]);
        $this->requestAs($guest,'GET',$history)->assertForbidden();
        $this->requestAs($member,'PATCH',$p.'issues/'.$issue.'/', ['priority'=>'high'])->assertNoContent();
        $this->requestAs($member,'GET',$history)->assertOk()->assertJsonCount(2,'results');
        $this->requestAs($member,'GET',$history.$version.'/')->assertOk()->assertJsonPath('priority','high');
    }

    public function test_project_admin_invites_and_intake_definitions_have_scoped_lifecycles(): void
    {
        $owner = $this->actor('manager@example.test');
        $member = $this->actor('teammate@example.test');
        $ws = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Alpha','slug'=>'alpha'])->assertCreated()->json('id');
        $p = $this->requestAs($owner,'POST','/api/workspaces/alpha/projects/',['name'=>'Private','identifier'=>'NEW','intake_view'=>true])->assertCreated()->json('id');
        Workspaces::addMember($ws,$member[0],15,$owner[0]);
        $root = '/api/workspaces/alpha/projects/'.$p.'/';
        $this->requestAs($member,'GET',$root.'invitations/')->assertForbidden();
        $email = ['email'=>'teammate@example.test','role'=>15];
        $reply = $this->requestAs($owner,'POST',$root.'invitations/',['emails'=>[$email]])->assertOk();
        $url = parse_url($reply->json('invitation_links.0.url'));
        parse_str($url['query'],$query);
        $token = substr($url['fragment'],strlen('token='));
        $invite = $query['invitation_id'];
        $this->requestAs($owner,'POST',$root.'invitations/',['emails'=>[$email]])->assertOk()->assertJsonCount(0,'invitation_links');
        $this->requestAs($owner,'GET',$root.'invitations/')->assertOk()->assertJsonCount(1)->assertDontSee($token);
        $this->requestAs($owner,'GET',$root.'invitations/'.$invite.'/')->assertOk()->assertJsonPath('project.id',$p);
        $this->requestAs($member,'POST',$root.'join/'.$invite.'/', ['accepted'=>true,'token'=>$token])->assertOk();
        $this->requestAs($member,'GET',$root.'invitations/')->assertForbidden();
        $this->requestAs($owner,'DELETE',$root.'invitations/'.$invite.'/')->assertNoContent();
        $this->requestAs($owner,'GET',$root.'invitations/'.$invite.'/')->assertNotFound();
        $default = $this->requestAs($member,'GET',$root.'inboxes/')->assertOk()->assertJsonPath('is_default',true)->json('id');
        $this->requestAs($member,'DELETE',$root.'intakes/'.$default.'/')->assertStatus(400);
        $extra = $this->requestAs($member,'POST',$root.'intakes/',['name'=>'Second queue'])->assertCreated()->json('id');
        $this->requestAs($member,'POST',$root.'inboxes/',['name'=>'Second queue'])->assertStatus(400);
        $this->requestAs($owner,'DELETE',$root.'inboxes/'.$extra.'/')->assertNoContent();
    }

    public function test_preferences_and_roster_follow_the_current_membership_and_workspace_admin_controls_themes(): void
    {
        $owner = $this->actor('owner@example.test');
        $member = $this->actor('member@example.test');
        $workspace = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Alpha','slug'=>'alpha'])->assertCreated()->json('id');
        $base = '/api/workspaces/alpha/';
        $project = $this->requestAs($owner,'POST',$base.'projects/',['name'=>'Design','identifier'=>'DES'])->assertCreated()->json('id');
        Workspaces::addMember($workspace,$member[0],15,$owner[0]);
        Projects::addMember($workspace,$project,$member[0],15,$owner[0]);
        $projectRoot = $base.'projects/'.$project.'/';
        $this->requestAs($member,'POST',$base.'workspace-views/',['view_props'=>['order'=>'priority']])->assertNoContent();
        $this->requestAs($member,'POST',$projectRoot.'project-views/',['view_props'=>['group'=>'state'],'sort_order'=>42])->assertNoContent();
        $this->requestAs($member,'POST',$base.'user-favorite-projects/', ['project'=>$project])->assertNoContent();
        $this->assertDatabaseHas('user_favorites',['user_id'=>$member[0],'entity_identifier'=>$project,'entity_type'=>'project']);
        $this->requestAs($member,'DELETE',$base.'user-favorite-projects/'.$project.'/')->assertNoContent();
        $this->requestAs($member,'GET',$base.'project-identifiers/?name=des')->assertOk()->assertJsonPath('identifiers.0.project',$project);
        $this->requestAs($owner,'DELETE',$base.'project-identifiers/', ['name'=>'des'])->assertStatus(400);
        DB::table('profiles')->where('user_id',$member[0])->update(['last_workspace_id'=>$workspace]);
        $this->requestAs($member,'GET','/api/users/last-visited-workspace/')->assertOk()->assertJsonPath('project_details.0.project.id',$project);
        $prefs = $projectRoot.'preferences/member/';
        $this->requestAs($member,'PATCH',$prefs.$owner[0].'/', ['theme'=>'light'])->assertForbidden();
        $this->requestAs($member,'PATCH',$prefs.$member[0].'/', ['theme'=>'light'])->assertOk()->assertJsonPath('preferences.theme','light');
        $this->requestAs($member,'GET',$prefs.$member[0].'/')->assertOk()->assertJsonPath('member_id',$member[0]);
        $this->requestAs($member,'GET',$base.'project-members/')->assertOk()->assertJsonCount(2,$project);
        $theme = $this->requestAs($owner,'POST',$base.'workspace-themes/',['name'=>'Ocean','colors'=>['primary'=>'#444444']])->assertCreated()->json('id');
        $this->requestAs($member,'GET',$base.'workspace-themes/')->assertForbidden();
        $this->requestAs($owner,'GET',$base.'workspace-themes/')->assertOk()->assertJsonPath('0.id',$theme);
        $this->requestAs($owner,'PATCH',$base.'workspace-themes/'.$theme.'/', ['name'=>'Deep ocean'])->assertOk();
        $this->requestAs($owner,'GET',$base.'workspace-themes/'.$theme.'/')->assertOk()->assertJsonPath('name','Deep ocean');
        $this->requestAs($owner,'DELETE',$base.'workspace-themes/'.$theme.'/')->assertNoContent();
        $this->requestAs($owner,'GET',$base.'workspace-themes/'.$theme.'/')->assertNotFound();
        DB::table('project_members')->where('project_id',$project)->where('member_id',$member[0])->update(['is_active'=>false]);
        $this->requestAs($member,'GET',$prefs.$member[0].'/')->assertForbidden();
        $this->requestAs($member,'GET',$base.'project-members/')->assertOk()->assertExactJson([]);
        $this->requestAs($owner,'GET',$base.'project-members/')->assertOk()->assertJsonCount(1,$project);
    }
}
