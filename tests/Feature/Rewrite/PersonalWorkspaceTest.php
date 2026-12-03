<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PersonalWorkspaceTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_workspace_bootstrap_and_personal_collections_scope_every_member_and_project(): void
    {
        $actor = $this->actor('owner@example.test');
        $other = $this->actor('member@example.test');
        $ws = $this->requestAs($actor,'POST','/api/workspaces/',['name'=>'Team','slug'=>'team'])->assertCreated()->json('id');
        Workspaces::addMember($ws, $other[0], 15, $actor[0]);
        $base = '/api/workspaces/team/';
        $project = $this->requestAs($actor,'POST',$base.'projects/',['name'=>'Private','network'=>0,'identifier'=>'PR'])->json('id');
        $this->requestAs($actor,'GET',$base.'workspace-members/me/')->assertJsonPath('member',$actor[0]);
        $this->requestAs($actor,'GET','/api/users/me/workspaces/team/project-roles/')->assertJsonPath($project,20);
        $this->requestAs($other,'GET',$base.'states/')->assertExactJson([]);
        $this->requestAs($actor,'GET',$base.'states/')->assertJsonCount(5);
        $this->requestAs($actor,'GET',$base.'sidebar-preferences/')->assertJsonPath('drafts.is_pinned',true);
        $this->requestAs($actor,'PATCH',$base.'sidebar-preferences/',[['key'=>'drafts','is_pinned'=>false]])->assertOk();
        $this->requestAs($other,'GET',$base.'sidebar-preferences/')->assertJsonPath('drafts.is_pinned',true);
        $this->requestAs($actor,'GET',$base.'user-properties/')->assertJsonPath('navigation_project_limit',10);
        $this->requestAs($other,'GET',$base.'home-preferences/')->assertOk()->assertJsonCount(3);
        $sticky = $this->requestAs($actor,'POST',$base.'stickies/',['name'=>'Note','description_html'=>'<p>Visible reminder</p>'])->assertCreated()->json('id');
        $this->requestAs($actor,'GET',$base.'stickies/?query=reminder')->assertJsonPath('results.0.id',$sticky);
        $this->requestAs($other,'GET',$base.'stickies/')->assertJsonPath('total_count',0);
        $this->requestAs($other,'PATCH',$base.'stickies/'.$sticky.'/', ['name'=>'foreign'])->assertNotFound();
        $draft = $this->requestAs($actor,'POST',$base.'draft-issues/',['name'=>'Private draft','project_id'=>$project,'description_html'=>'<p>Legacy rich content</p>',
            'description_json'=>['type'=>'doc','content'=>[['type'=>'paragraph']]],'description_binary'=>base64_encode(chr(2).chr(0).chr(255))])->assertCreated()->json('id');
        $this->requestAs($other,'GET',$base.'draft-issues/')->assertJsonPath('total_count',0);
        $this->requestAs($other,'POST',$base.'draft-issues/',['name'=>'Unauthorized','project_id'=>$project])->assertForbidden();
        $this->requestAs($actor,'GET',$base.'workspace-members/me/')->assertJsonPath('draft_issue_count',1);
        $this->requestAs($other,'POST',$base.'draft-to-issue/'.$draft.'/', ['name'=>'stolen'])->assertNotFound();
        $this->requestAs($actor,'POST',$base.'draft-to-issue/'.$draft.'/', ['name'=>'Published'])->assertCreated();
        $this->assertDatabaseHas('issues',['project_id'=>$project,'name'=>'Published']);
        $copy=DB::table('issues')->where('project_id',$project)->where('name','Published')->select('description_json')
            ->selectRaw("encode(description_binary, 'base64') as snapshot")->first();
        $this->assertSame(base64_encode(chr(2).chr(0).chr(255)),$copy->snapshot);
        $this->assertSame('doc',json_decode($copy->description_json,true)['type']);
        $this->requestAs($actor,'GET',$base.'draft-issues/'.$draft.'/')->assertNotFound();
        $note = (string) Str::uuid();
        DB::table('notifications')->insert(['id'=>$note,'created_at'=>now(),'updated_at'=>now(),'workspace_id'=>$ws,
            'project_id'=>$project,'receiver_id'=>$actor[0],'triggered_by_id'=>$actor[0],'entity_name'=>'issue','entity_identifier'=>DB::table('issues')->where('project_id',$project)->value('id'),
            'title'=>'Attention','message_html'=>'<p>Attention</p>','message_stripped'=>'Attention','sender'=>'issue_activity']);
        $inbox = $base.'users/notifications/';
        $this->requestAs($actor,'GET',$inbox.'unread/')->assertJsonPath('total_unread_notifications_count',1);
        $this->requestAs($other,'POST',$inbox.$note.'/read/')->assertNotFound();
        $this->requestAs($actor,'POST',$inbox.$note.'/read/')->assertOk();
        $this->requestAs($actor,'GET',$inbox.'unread/')->assertJsonPath('total_unread_notifications_count',0);
        $this->requestAs($actor,'POST',$inbox.$note.'/archive/')->assertOk();
        $this->requestAs($actor,'GET',$inbox)->assertExactJson([]);
        $this->requestAs($actor,'GET',$inbox.'?archived=true')->assertJsonPath('0.title','Attention');
        $this->requestAs($actor,'DELETE',$inbox.$note.'/archive/')->assertOk();
        $this->requestAs($actor,'DELETE',$inbox.$note.'/read/')->assertOk();
        $this->requestAs($actor,'GET',$inbox.'unread/')->assertJsonPath('total_unread_notifications_count',1);

        DB::table('workspace_members')->where('workspace_id',$ws)->where('member_id',$actor[0])->update(['is_active'=>false]);
        $this->requestAs($actor,'GET',$base.'stickies/')->assertForbidden();
        $this->requestAs($actor,'POST',$inbox.$note.'/archive/')->assertForbidden();
        $this->assertDatabaseHas('notifications',['id'=>$note,'archived_at'=>null,'read_at'=>null]);

        $this->requestAs($actor,'GET',$base.'workspace-members/me/')->assertForbidden();
    }

    public function test_recent_visits_follow_real_detail_reads_deduplicate_and_expire_at_twenty(): void
    {
        $owner = $this->actor('recent-owner@example.test');
        $other = $this->actor('recent-other@example.test');
        $base = '/api/workspaces/history/';
        $ws = $this->requestAs($owner, 'POST', '/api/workspaces/', ['slug'=>'history','name'=>'History'])->assertCreated()->json('id');
        Workspaces::addMember($ws, $other[0], 15, $owner[0]);
        $project = $this->requestAs($owner, 'POST', $base.'projects/', ['identifier'=>'H','name'=>'History','network'=>0])->assertCreated()->json('id');
        $path = $base.'projects/'.$project.'/';
        $this->requestAs($owner, 'GET', $path)->assertOk();
        $this->requestAs($owner, 'GET', $base.'recent-visits/')->assertJsonPath('0.entity_data.name', 'History');
        $page = $this->requestAs($owner, 'POST', $path.'pages/', ['name'=>'Private notes','access'=>1])->assertCreated()->json('id');
        $this->requestAs($owner, 'GET', $path.'pages/'.$page.'/?track_visit=false')->assertOk();
        $this->requestAs($owner, 'GET', $base.'recent-visits/?entity_name=page')->assertExactJson([]);
        $this->requestAs($owner, 'GET', $path.'pages/'.$page.'/')->assertOk();
        $this->requestAs($owner, 'GET', $base.'recent-visits/?entity_name=page')->assertJsonPath('0.entity_identifier', $page);
        for ($i=0; $i<21; $i++) {
            $issue = $this->requestAs($owner, 'POST', $path.'issues/', ['name'=>'Item '.$i])->assertCreated()->json('id');
            $this->requestAs($owner, 'GET', $path.'issues/'.$issue.'/')->assertOk();
        }
        $this->requestAs($owner, 'GET', $path.'issues/'.$issue.'/')->assertOk();
        $this->requestAs($owner, 'GET', $base.'recent-visits/')->assertJsonCount(20)->assertJsonPath('0.entity_data.name', 'Item 20');
        $this->assertSame(20, DB::table('user_recent_visits')->where('workspace_id', $ws)->where('user_id', $owner[0])->whereNull('deleted_at')->count());
        $this->requestAs($other, 'GET', $path.'issues/'.$issue.'/')->assertForbidden();
        $this->requestAs($other, 'GET', $base.'recent-visits/')->assertExactJson([]);
        DB::table('project_members')->where('member_id', $owner[0])->where('project_id', $project)->update(['is_active'=>false]);
        $this->requestAs($owner, 'GET', $base.'recent-visits/')->assertExactJson([]);
    }

    public function test_profile_tabs_and_analytics_read_only_visible_work_with_real_groups_and_dates(): void
    {
        $owner = $this->actor('analytics-owner@example.test');
        $outsider = $this->actor('other@example.test');
        $guest = $this->actor('analytics-guest@example.test');
        $ws = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Chart team','slug'=>'chart-team'])->assertCreated()->json('id');
        Workspaces::addMember($ws,$guest[0],5,$owner[0]);
        $base = '/api/workspaces/chart-team/';
        $project = $this->requestAs($owner,'POST',$base.'projects/',['name'=>'Plan','identifier'=>'PLAN','network'=>0])->assertCreated()->json('id');
        $item = $this->requestAs($owner,'POST',$base.'projects/'.$project.'/issues/',['name'=>'Count me','priority'=>'high','assignee_ids'=>[$owner[0]]])->assertCreated()->json('id');
        $person = '/chart-team/profile/'.$owner[0].'/';
        foreach (['','assigned/','created/','subscribed/','activity/'] as $tab) {
            $this->requestAs($owner,'GET',$person.$tab)->assertOk();
        }
        $this->requestAs($owner,'GET',$person.'missing/')->assertNotFound();
        $this->requestAs($owner,'GET','/chart-team/profile/'.$outsider[0].'/')->assertNotFound();
        $this->requestAs($outsider,'GET',$person)->assertNotFound();
        $this->requestAs($guest,'GET',$base.'user-issues/'.$owner[0].'/?assignees='.$owner[0])->assertJsonPath('total_count',0);
        $this->requestAs($owner,'GET',$base.'user-issues/'.$owner[0].'/?assignees='.$owner[0])->assertJsonPath('results.0.id',$item)->assertJsonPath('results.0.assignee_ids.0',$owner[0]);
        $this->requestAs($owner,'GET',$base.'user-issues/'.$owner[0].'/?subscriber='.$owner[0])->assertJsonPath('total_count',1);
        $profileItems = $base.'user-issues/'.$owner[0].'/?type=created';
        $this->requestAs($owner, 'GET', $profileItems.'&priority=low')->assertJsonPath('total_count', 0);
        $this->requestAs($owner, 'GET', $profileItems.'&priority=high&state_group=backlog&order_by=-priority')->assertJsonPath('results.0.id', $item);
        $this->requestAs($owner, 'GET', $profileItems.'&group_by=priority&layout=kanban&order_by=sort_order&cursor=30:0:0&per_page=30')
            ->assertOk()->assertJsonPath('grouped_by', 'priority')->assertJsonPath('results.high.results.0.id', $item)->assertJsonPath('results.high.total_results', 1);
        $this->requestAs($owner, 'GET', $profileItems.'&group_by=labels__id')->assertJsonPath('results.None.results.0.id', $item);
        $this->requestAs($guest, 'GET', $profileItems.'&group_by=priority')->assertJsonPath('total_count', 0);
        $this->requestAs($owner, 'GET', $profileItems.'&order_by=target_date')->assertOk()->assertJsonPath('results.0.id', $item);
        $this->requestAs($owner, 'GET', $profileItems.'&order_by=bogus')->assertBadRequest();
        $this->requestAs($owner,'GET',$base.'user-activity/'.$owner[0].'/')->assertJsonPath('results.0.actor_detail.id',$owner[0])->assertJsonPath('results.0.issue_detail.id',$item);
        $this->requestAs($guest,'GET','/chart-team/analytics/work-items/')->assertForbidden();
        $this->requestAs($guest,'GET',$base.'advance-analytics/')->assertForbidden();
        $this->requestAs($owner,'GET',$base.'advance-analytics/?tab=work-items')->assertJsonPath('total_work_items.count',1);
        $this->requestAs($owner,'GET',$base.'advance-analytics/?tab=work-items&date_filter=yesterday')->assertJsonPath('total_work_items.count',0);
        $this->requestAs($owner,'GET',$base.'advance-analytics-charts/?type=projects')->assertJsonPath('0.key','work_items')->assertJsonPath('0.count',1);
        $this->requestAs($owner,'GET',$base.'advance-analytics-charts/?type=work-items')->assertJsonPath('data.0.created_issues',1);
        $charts = $base.'advance-analytics-charts/?type=custom-work-items&x_axis=';
        $this->requestAs($owner,'GET',$charts.'PRIORITY&group_by=ASSIGNEES')->assertJsonPath('data.0.'.$owner[0],1);
        $this->requestAs($owner,'GET',$charts.'INVALID')->assertBadRequest();
        $this->requestAs($owner,'GET',$base.'advance-analytics-stats/')->assertJsonPath('0.project_id',$project)->assertJsonPath('0.backlog_work_items',1);
        $dashboard='/api/users/me/workspaces/chart-team/';
        $this->requestAs($owner,'GET',$dashboard.'dashboard/')->assertOk()->assertJsonPath('assigned_issues_count',1)->assertJsonPath('pending_issues_count',1);
        $this->requestAs($owner,'GET',$dashboard.'activity-graph/')->assertOk()->assertJsonPath('0.created_date',now()->utc()->toDateString());
        $this->requestAs($owner,'GET',$dashboard.'issues-completed-graph/?month=13')->assertUnprocessable();
        $this->requestAs($guest,'GET',$dashboard.'dashboard/')->assertOk()->assertJsonPath('assigned_issues_count',0)->assertJsonCount(0,'issue_activities');
        $projectBase=$base.'projects/'.$project.'/';
        $this->requestAs($owner,'GET',$projectBase.'advance-analytics/?tab=work-items')->assertOk()->assertJsonPath('total_work_items.count',1);
        $this->requestAs($owner,'GET',$projectBase.'advance-analytics-stats/?type=work-items')->assertOk()
            ->assertJsonPath('0.assignee_id',$owner[0])->assertJsonPath('0.backlog_work_items',1);
        $this->requestAs($owner,'GET',$projectBase.'advance-analytics-charts/?type=custom-work-items&x_axis=PRIORITY&group_by=ASSIGNEES')
            ->assertOk()->assertJsonPath('data.0.'.$owner[0],1);
        $this->requestAs($owner,'GET',$projectBase.'advance-analytics-charts/?type=work-items')->assertOk()->assertJsonPath('data.0.created_issues',1);
        $this->requestAs($owner,'GET',$projectBase.'advance-analytics/?cycle_id='.(string)Str::uuid())->assertNotFound();
        $this->requestAs($guest,'GET',$projectBase.'advance-analytics-charts/?type=work-items')->assertForbidden();
        $this->requestAs($owner,'GET',$base.'project-stats/?fields=total_issues,total_members')->assertJsonPath('0.total_issues',1)->assertJsonPath('0.total_members',1);
        $this->requestAs($owner,'GET',$base.'project-stats/?project_ids='.(string) Str::uuid())->assertExactJson([]);
        $today=now()->utc()->startOfDay();
        $cycle=$this->requestAs($owner,'POST',$projectBase.'cycles/', ['name'=>'Launch','start_date'=>$today->copy()->subDay()->toDateString(),'end_date'=>$today->toDateString()])->assertCreated()->json('id');
        $this->requestAs($owner,'POST',$projectBase.'cycles/'.$cycle.'/cycle-issues/', ['issues'=>[$item]])->assertCreated();
        DB::table('issues')->where('id',$item)->update(['created_at'=>$today->copy()->subMonth(),'completed_at'=>$today]);
        $this->requestAs($owner,'GET',$projectBase.'advance-analytics-charts/?type=work-items&cycle_id='.$cycle)->assertOk()->assertJsonPath('data.1.created_issues',1);
        $this->requestAs($owner,'GET',$dashboard.'issues-completed-graph/?month='.$today->month)->assertOk()->assertJsonPath('0.completed_count',1)->assertJsonPath('0.week',$today->isoWeek()%4);
        \App\Workspaces\Projects::addMember($ws,$project,$guest[0],5,$owner[0]);
        DB::table('projects')->where('id',$project)->update(['guest_view_all_features'=>false]);
        $this->requestAs($guest,'GET',$projectBase.'advance-analytics-charts/?type=custom-work-items&x_axis=PRIORITY')->assertOk()->assertJsonCount(0,'data');
        $this->requestAs($guest,'GET',$projectBase.'advance-analytics-stats/')->assertForbidden();
        $this->requestAs($owner,'GET',$base.'estimates/')->assertOk();
        $this->requestAs($owner,'GET',$base.'labels/')->assertOk();
    }

    public function test_a_real_assignment_and_subsequent_mutations_notify_only_authorized_recipients(): void
    {
        $owner = $this->actor('tracker@example.test');
        $member = $this->actor('member@example.test');
        $base = '/api/workspaces/notify/';
        $ws = $this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'notify','name'=>'Team'])->assertCreated()->json('id');
        Workspaces::addMember($ws,$member[0],15,$owner[0]);
        $project = $this->requestAs($owner,'POST',$base.'projects/',['name'=>'Project','identifier'=>'PR','network'=>0])->assertCreated()->json('id');
        \App\Workspaces\Projects::addMember($ws,$project,$member[0],15,$owner[0]);
        $issues = $base.'projects/'.$project.'/issues/';
        $issue = $this->requestAs($owner,'POST',$issues,['name'=>'Assign me'])->assertCreated()->json('id');
        $this->requestAs($owner,'PATCH',$issues.$issue.'/', ['assignee_ids'=>[$member[0]]])->assertNoContent();
        $this->requestAs($owner,'PATCH',$issues.$issue.'/', ['assignee_ids'=>[$member[0]]])->assertNoContent();
        $inbox = $base.'users/notifications/';
        $this->requestAs($member,'GET',$inbox.'unread/')->assertJsonPath('total_unread_notifications_count',1);
        $this->requestAs($member,'GET',$inbox)->assertJsonPath('0.data.issue.name','Assign me')->assertJsonPath('0.data.issue_activity.field','assignees')->assertJsonPath('0.sender','in_app:issue_activities:assigned');
        $this->requestAs($owner,'GET',$inbox)->assertExactJson([]);
        $this->assertDatabaseHas('email_notification_logs',['receiver_id'=>$member[0],'entity_identifier'=>$issue]);
        DB::table('user_notification_preferences')->where('user_id',$member[0])->update(['property_change'=>false]);
        $this->requestAs($owner,'PATCH',$issues.$issue.'/', ['name'=>'Renamed'])->assertNoContent();
        $this->assertSame(1,DB::table('email_notification_logs')->where('receiver_id',$member[0])->where('entity_identifier',$issue)->count());
        $this->requestAs($member,'GET',$inbox)->assertJsonCount(2);
        $commentPath=$issues.$issue.'/comments/';
        $comment=$this->requestAs($owner,'POST',$commentPath,['comment_html'=>'<p>Private discussion</p>'])->assertCreated()->json('id');
        $notices=collect($this->requestAs($member,'GET',$inbox)->assertOk()->json());
        $notice=$notices->firstWhere('data.issue_activity.comment_id',$comment);
        $this->assertSame('Private discussion',$notice['data']['issue_activity']['issue_comment']);
        $this->requestAs($owner,'DELETE',$commentPath.$comment.'/')->assertNoContent();
        $this->requestAs($member,'GET',$inbox.$notice['id'].'/')->assertOk()->assertJsonPath('data.issue_activity.comment_id',null)
            ->assertDontSee('Private discussion');
        $before=DB::table('notifications')->where('receiver_id',$member[0])->count();
        DB::table('workspace_members')->where('member_id',$member[0])->where('workspace_id',$ws)->update(['role'=>5]);
        DB::table('projects')->where('id',$project)->update(['guest_view_all_features'=>false]);
        $this->requestAs($member,'GET',$inbox)->assertExactJson([]);
        $this->requestAs($owner,'PATCH',$issues.$issue.'/', ['name'=>'Only visible to writer'])->assertNoContent();
        $this->assertSame($before,DB::table('notifications')->where('receiver_id',$member[0])->count());
    }
}
