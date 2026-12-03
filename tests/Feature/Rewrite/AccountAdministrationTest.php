<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class AccountAdministrationTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_default_native_worker_records_a_failed_job_in_the_local_installation(): void
    {
        // The database fixture also supports PostgreSQL through an explicit connection override.
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('This check exercises the default local SQLite configuration.');
        }
        $id = (string) \Illuminate\Support\Str::uuid();
        app('queue.failer')->log('database', 'domain', json_encode(['uuid'=>$id]), 'disposable fixture');
        $this->assertDatabaseHas('laravel_mail_failed_jobs', ['uuid'=>$id, 'queue'=>'domain']);
    }

    public function test_instance_creation_restriction_blocks_regular_users(): void
    {
        $newcomer = $this->actor('newcomer@example.test');
        DB::table('instance_configurations')->where('key', 'DISABLE_WORKSPACE_CREATION')->update(['value'=>'1']);
        $this->requestAs($newcomer, 'POST', '/api/workspaces/', ['name'=>'禁止','slug'=>'blocked'])->assertForbidden();
        $this->assertDatabaseMissing('workspaces', ['slug'=>'blocked']);
    }

    public function test_expired_workspace_invitation_cannot_be_used_or_claimed_and_reissuing_replaces_it(): void
    {
        $admin=$this->actor('invite-admin@example.test');
        $recipient=$this->actor('recipient@example.test');
        $base='/api/workspaces/ops/';
        $workspace=$this->requestAs($admin,'POST','/api/workspaces/',['slug'=>'ops','name'=>'受付'])->assertCreated()->json('id');
        $this->requestAs($admin,'PATCH',$base.'backtask-mode/',['enabled'=>true])->assertOk();
        $input=['emails'=>[['email'=>'recipient@example.test','role'=>15]]];
        $link=$this->requestAs($admin,'POST',$base.'invitations/',$input)->assertOk()->json('invite_links.0.url');
        parse_str(parse_url($link,PHP_URL_QUERY),$q);
        parse_str(parse_url($link,PHP_URL_FRAGMENT),$hash);
        $pending=DB::table('workspace_member_invites')->where('id',$q['invitation_id']);
        $this->assertNotNull($pending->value('expires_at'));
        $pending->update(['expires_at'=>now()->subMinute()]);
        $join=$base.'invitations/'.$q['invitation_id'].'/join/';
        $this->requestAs($recipient,'GET',$join)->assertGone();
        $this->requestAs($recipient,'POST',$join,['accepted'=>true,'token'=>$hash['token']])->assertGone();
        $this->requestAs($recipient,'GET','/api/users/me/workspaces/invitations/')->assertJsonCount(0);
        $again=$this->requestAs($admin,'POST',$base.'invitations/',$input)->assertOk()->json('invite_links.0.url');
        $this->assertNotSame($link,$again);
        parse_str(parse_url($again,PHP_URL_QUERY),$fresh);
        parse_str(parse_url($again,PHP_URL_FRAGMENT),$proof);
        $this->requestAs($recipient,'POST',$base.'invitations/'.$fresh['invitation_id'].'/join/',['accepted'=>true,'token'=>$proof['token']])->assertOk();
        $this->assertDatabaseHas('workspace_members',['workspace_id'=>$workspace,'member_id'=>$recipient[0],'role'=>15]);
    }

    public function test_workspace_language_project_creation_role_and_text_rules_are_effective(): void
    {
        $admin=$this->actor('policy-admin@example.test');
        $member=$this->actor('policy-member@example.test');
        $base='/api/workspaces/preferences/';
        $workspace=$this->requestAs($admin,'POST','/api/workspaces/',['name'=>'設定','slug'=>'preferences'])->json('id');
        $this->requestAs($admin,'PATCH',$base.'backtask-mode/',['enabled'=>true])->assertOk();
        $prefs=$base.'backtask-preferences/';
        $this->requestAs($admin,'PATCH',$prefs,['default_language'=>'en','project_creation_role'=>20,'text_format'=>'backlog'])->assertOk();
        Workspaces::addMember($workspace,$member[0],15,$admin[0]);
        $this->assertDatabaseHas('profiles',['user_id'=>$member[0],'language'=>'en']);
        $this->requestAs($member,'PATCH',$prefs,['project_creation_role'=>15])->assertForbidden();
        $this->requestAs($member,'POST',$base.'projects/',['name'=>'未許可','identifier'=>'DENY'])->assertForbidden();
        $id=$this->requestAs($admin,'POST',$base.'projects/',['name'=>'文章','identifier'=>'DOC'])->assertCreated()->json('id');
        $path=$base.'projects/'.$id.'/';
        $this->requestAs($admin,'GET',$path.'text-format/')->assertJsonPath('effective','backlog')->assertJsonPath('text_format','inherit');
        $input=['body'=>"* 確認\n\n''新規''の記法\n\n{code}\n''原文''\n{/code}"];
        $view=$this->requestAs($admin,'POST',$path.'wiki/preview/',$input)->assertOk()->assertJsonPath('headings.0.text','確認')->json('html');
        $this->assertStringContainsString('<strong>新規</strong>',$view);
        $this->assertStringContainsString("''原文''",$view);
        $this->requestAs($admin,'PATCH',$path.'text-format/',['text_format'=>'markdown'])->assertOk()->assertJsonPath('effective','markdown');
        $this->requestAs($admin,'POST',$path.'wiki/preview/',$input)->assertOk()->assertJsonCount(0,'headings');
        $this->requestAs($admin,'PATCH',$base.'backtask-mode/',['enabled'=>false])->assertOk();
        $this->requestAs($member,'POST',$base.'projects/',['name'=>'標準','identifier'=>'NATIVE'])->assertCreated();
    }

    public function test_a_departed_profile_keeps_no_personal_data_and_another_workspace_cannot_see_it(): void
    {
        $admin = $this->actor('manager@example.test');
        $departed = $this->actor('retired@example.test');
        $guest = $this->actor('viewer@example.test');
        $other = $this->actor('outsider@example.test');
        $base = '/api/workspaces/community/';
        $workspace = $this->requestAs($admin, 'POST', '/api/workspaces/', ['name'=>'共同制作','slug'=>'community'])->json('id');
        $this->requestAs($admin, 'PATCH', $base.'backtask-mode/', ['enabled'=>true])->assertOk();
        Workspaces::addMember($workspace, $departed[0], 15, $admin[0]);
        Workspaces::addMember($workspace, $guest[0], 5, $admin[0]);
        $this->requestAs($departed, 'POST', $base.'members/leave/')->assertNoContent();
        $url = $base.'user-profile/'.$departed[0].'/';
        $this->requestAs($admin, 'GET', $url)->assertOk()->assertExactJson([
            'user_data'=>['id'=>$departed[0], 'is_active'=>false], 'project_data'=>[],
        ]);
        $this->requestAs($admin, 'GET', $base.'user-activity/'.$departed[0].'/')->assertNotFound();
        $this->requestAs($admin, 'GET', $base.'user-profile/'.$other[0].'/')->assertNotFound();
        $this->requestAs($guest, 'GET', $url)->assertNotFound();
        $this->requestAs($admin, 'GET', '/community/profile/'.$departed[0].'/')->assertOk()->assertDontSee('retired@example.test');
        $this->requestAs($admin, 'POST', $base.'members/', ['email'=>'retired@example.test','role'=>15])->assertCreated();
        $this->requestAs($admin, 'GET', $url)->assertOk()->assertJsonPath('user_data.email','retired@example.test');
    }

    public function test_hourly_and_daily_mail_are_released_only_after_each_recipients_utc_boundary(): void
    {
        $this->travelTo(now()->utc()->setTime(9, 12));
        $admin = $this->actor('digest-admin@example.test');
        $hourly = $this->actor('hourly@example.test');
        $daily = $this->actor('daily@example.test');
        $base = '/api/workspaces/newsroom/';
        $ws = $this->requestAs($admin, 'POST', '/api/workspaces/', ['name'=>'編集室','slug'=>'newsroom'])->json('id');
        $project = $this->requestAs($admin, 'POST', $base.'projects/', ['name'=>'報告','identifier'=>'DIG'])->json('id');
        foreach ([[$hourly, 60], [$daily, 1440]] as [$member, $minutes]) {
            Workspaces::addMember($ws, $member[0], 15, $admin[0]);
            Projects::addMember($ws, $project, $member[0], 15, $admin[0]);
            $this->requestAs($member, 'PATCH', '/api/users/me/notification-preferences/', ['digest_minutes'=>$minutes])
                ->assertOk()->assertJsonPath('digest_minutes', $minutes);
        }
        $issues = $base.'projects/'.$project.'/issues/';
        $issue = $this->requestAs($admin, 'POST', $issues, ['name'=>'日報'])->assertCreated()->json('id');
        $this->requestAs($admin, 'PATCH', $issues.$issue.'/', ['assignee_ids'=>[$hourly[0], $daily[0]]])->assertNoContent();
        config(['plane.notification_driver'=>'laravel', 'plane_mail.use_instance_settings'=>false, 'plane_mail.defaults.EMAIL_HOST'=>'localhost']);
        $pending = fn () => $this->artisan('plane:publish-issue-digests')->assertSuccessful();
        $pending();
        $this->assertDatabaseCount('laravel_digest_deliveries', 0);
        $this->travelTo(now()->utc()->setTime(10, 0));
        $pending();
        $this->assertDatabaseHas('laravel_digest_deliveries', ['receiver_id'=>$hourly[0]]);
        $this->assertDatabaseCount('laravel_digest_deliveries', 1);
        $this->travelTo(now()->utc()->addDay()->startOfDay());
        $pending();
        $pending();
        $this->assertDatabaseHas('laravel_digest_deliveries', ['receiver_id'=>$daily[0]]);
        $this->assertDatabaseCount('laravel_digest_deliveries', 2);
        $this->travelBack();
    }

    public function test_project_lifecycle_reports_its_scope_and_records_destruction_after_project_access_ends(): void
    {
        $admin=$this->actor('project-admin@example.test');
        $member=$this->actor('project-member@example.test');
        $base='/api/workspaces/lifecycle/';
        $workspace=$this->requestAs($admin,'POST','/api/workspaces/',['slug'=>'lifecycle','name'=>'ライフサイクル'])->json('id');
        $project=$this->requestAs($admin,'POST',$base.'projects/',['name'=>'制作','identifier'=>'MAKE'])->json('id');
        $path=$base.'projects/'.$project.'/';
        $this->requestAs($admin,'PATCH',$base.'backtask-mode/',['enabled'=>false])->assertOk();
        $this->requestAs($admin,'GET','/lifecycle/settings/projects/')->assertRedirect('/lifecycle/settings/projects/'.$project.'/');
        Workspaces::addMember($workspace,$member[0],15,$admin[0]);
        Projects::addMember($workspace,$project,$member[0],15,$admin[0]);
        $this->requestAs($admin,'PATCH',$base.'backtask-mode/',['enabled'=>true])->assertOk();
        $this->requestAs($admin,'GET','/lifecycle/settings/projects/')->assertOk()->assertViewHas('boot',fn($boot)=>$boot['screen']==='settings-projects');
        $this->requestAs($admin,'POST',$path.'issues/',['name'=>'原稿'])->assertCreated();
        $this->requestAs($member,'GET',$path.'lifecycle-impact/')->assertForbidden();
        $this->requestAs($admin,'GET',$path.'lifecycle-impact/')->assertOk()->assertJsonPath('issues',1)->assertJsonPath('members',2);
        $this->requestAs($admin,'POST',$path.'archive/')->assertNoContent();
        $this->requestAs($admin,'DELETE',$path.'archive/')->assertNoContent();
        $this->requestAs($admin,'DELETE',$path)->assertNoContent();
        $this->requestAs($admin,'GET',$base.'backtask-operations/audit/?action=project.deleted')->assertOk()->assertJsonPath('data.0.target_id',$project);
    }
}
