<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class BacktaskModeTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;
    use SignsInFixtureAccount;

    public function test_fresh_workspaces_default_to_backtask_and_only_admins_can_opt_out_and_reenable(): void
    {
        $owner = $this->actor('mode-owner@example.test');
        $member = $this->actor('mode-member@example.test');
        $other = $this->actor('mode-other@example.test');
        $workspace = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Studio','slug'=>'studio'])->assertCreated()->json('id');
        $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Other','slug'=>'other'])->assertCreated();
        Workspaces::addMember($workspace,$member[0],15,$owner[0]);
        $api = '/api/workspaces/studio/';
        $project = $this->requestAs($owner,'POST',$api.'projects/',['name'=>'Website','identifier'=>'WEB'])->assertCreated()->json('id');
        $url = '/studio/projects/'.$project.'/';
        $properties = $api.'projects/'.$project.'/user-properties/';
        $before = $this->requestAs($owner,'GET',$properties)->assertOk()->json('display_filters');
        $this->assertDatabaseMissing('backtask_workspace_modes',['workspace_id'=>$workspace]);
        $this->requestAs($owner,'GET',$api.'backtask-mode/')->assertOk()->assertJsonPath('enabled',true);
        $this->requestAs($owner,'GET',$url.'board/')->assertOk()->assertViewHas('boot',
            fn($boot) => $boot['backtask'] === true && $boot['projectDisplay']['gantt'] === true);
        $this->requestAs($member,'PATCH',$api.'backtask-mode/',['enabled'=>false])->assertForbidden();
        $this->requestAs($other,'PATCH',$api.'backtask-mode/',['enabled'=>false])->assertForbidden();
        $this->requestAs($other,'GET',$api.'backtask-mode/')->assertForbidden();
        $this->requestAs($member,'GET',$api.'backtask-mode/')->assertOk()->assertJsonPath('enabled',true);
        $library = 'backtask-library/search/?kind=project';
        $this->requestAs($owner,'GET',$api.$library)->assertOk()->assertJsonCount(2,'workspaces');
        $this->requestAs($member,'GET',$api.$library)->assertOk()->assertJsonCount(1,'workspaces')->assertJsonPath('workspaces.0.slug','studio');
        $this->requestAs($owner,'GET',$url)->assertRedirect($url.'home/');
        $issues=$api.'projects/'.$project.'/issues/';
        $first=$this->requestAs($owner,'POST',$issues,['name'=>'デザイン ＡＢＣ','description_html'=>'<p>管理画面のまとめ</p>','target_date'=>'2026-12-10'])->assertCreated()->json('id');
        $this->requestAs($owner,'POST',$issues,['name'=>'デザイン 廃止','target_date'=>'2026-12-21'])->assertCreated();
        foreach (['でざいん abc','管理画面','でざいん NOT 廃止','廃棄 OR "デザイン ＡＢＣ"','WEB-1'] as $word) {
            $this->requestAs($owner,'GET',$issues.'?'.http_build_query(['keyword'=>$word,'due_from'=>'2026-12-01']))
                ->assertOk()->assertJsonCount(1,'results')->assertJsonPath('results.0.id',$first);
        }
        $this->requestAs($owner,'GET',$issues.'?keyword='.rawurlencode('でざいん').'&due_to=2026-12-11')->assertOk()->assertJsonCount(1,'results');
        $this->requestAs($member,'GET',$issues.'?keyword=abc')->assertForbidden();
        foreach (['home','board','gantt','wiki','files'] as $tab) $this->requestAs($owner,'GET',$url.$tab.'/')->assertOk();
        $this->requestAs($member,'GET',$url.'board/')->assertForbidden();
        $this->requestAs($owner,'GET',$properties)->assertOk()->assertJsonPath('display_filters',$before);
        $this->requestAs($owner,'PATCH',$api.'backtask-mode/',['enabled'=>false])->assertOk()->assertJsonPath('enabled',false);
        $this->requestAs($member,'GET',$api.'backtask-mode/')->assertOk()->assertJsonPath('enabled',false);
        $this->requestAs($owner,'GET','/api/workspaces/other/backtask-mode/')->assertOk()->assertJsonPath('enabled',true);
        $this->requestAs($owner,'GET','/api/workspaces/other/'.$library)->assertOk()->assertJsonCount(1,'workspaces')->assertJsonPath('workspaces.0.slug','other');
        $this->requestAs($owner,'GET',$url.'issues/')->assertOk()->assertViewHas('boot',
            fn($boot) => $boot['backtask'] === false && !isset($boot['projectDisplay']));
        $this->requestAs($owner,'GET',$url)->assertRedirect($url.'issues/');
        $this->requestAs($owner,'GET',$url.'gantt/')->assertNotFound();
        $this->requestAs($member,'PATCH',$api.'backtask-mode/',['enabled'=>true])->assertForbidden();
        $this->requestAs($owner,'PATCH',$api.'backtask-mode/',['enabled'=>true])->assertOk()->assertJsonPath('enabled',true);
        $this->requestAs($owner,'GET',$url.'board/')->assertOk()->assertViewHas('boot',fn($boot) => $boot['backtask'] === true);
        $this->requestAs($owner,'GET',$issues.$first.'/')->assertOk()->assertJsonPath('id',$first);
    }

    public function test_restored_workspace_without_a_mode_setting_opens_its_existing_project_in_backtask(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done'=>true]);
        [$cookies] = $this->loginFixtureAccount('owner@example.test');
        $project = '00000000-0000-0000-0000-000000000014';
        $workspace = DB::table('projects')->where('id',$project)->value('workspace_id');
        $this->assertDatabaseMissing('backtask_workspace_modes',['workspace_id'=>$workspace]);
        $this->call('GET','/api/workspaces/rewrite-fixture/backtask-mode/',[],$cookies)
            ->assertOk()->assertJsonPath('enabled',true);
        $url = '/rewrite-fixture/projects/'.$project.'/';
        $this->call('GET',$url,[],$cookies)->assertRedirect($url.'home/');
        $this->call('GET',$url.'board/',[],$cookies)->assertOk()->assertViewHas('boot',
            fn($boot) => $boot['backtask'] === true && $boot['projectId'] === $project);
    }

    public function test_archived_projects_keep_read_only_permalinks_and_restrict_restoration(): void
    {
        $admin = $this->actor('archive-owner@example.test');
        $member = $this->actor('archive-member@example.test');
        $workspace = $this->requestAs($admin,'POST','/api/workspaces/',['name'=>'保存','slug'=>'history'])->assertCreated()->json('id');
        $project = $this->requestAs($admin,'POST','/api/workspaces/history/projects/',['name'=>'保存済み','identifier'=>'HIS'])->assertCreated()->json('id');
        \App\Workspaces\Workspaces::addMember($workspace,$member[0],15,$admin[0]);
        \App\Workspaces\Projects::addMember($workspace,$project,$member[0],15,$admin[0]);
        $api='/api/workspaces/history/projects/'.$project.'/';
        $this->requestAs($admin,'PATCH','/api/workspaces/history/backtask-mode/',['enabled'=>true])->assertOk();
        $issue=$this->requestAs($admin,'POST',$api.'issues/',['name'=>'参照用'])->assertCreated()->json('id');
        $this->requestAs($member,'POST',$api.'archive/')->assertForbidden();
        $this->requestAs($admin,'POST',$api.'archive/')->assertNoContent();
        $this->requestAs($member,'GET','/history/browse/HIS-1/')->assertOk()->assertViewHas('boot',
            fn($boot)=>$boot['archive']['issue']->id===$issue && !$boot['archive']['mayRestore']);
        $this->requestAs($member,'PATCH',$api.'issues/'.$issue.'/', ['name'=>'変更'])->assertForbidden();
        $this->requestAs($member,'DELETE',$api.'archive/')->assertForbidden();
        \Illuminate\Support\Facades\DB::table('project_members')->where('project_id',$project)->where('member_id',$member[0])->update(['is_active'=>false]);
        $this->requestAs($member,'GET','/history/browse/HIS-1/')->assertForbidden();
        $this->requestAs($admin,'DELETE',$api.'archive/')->assertNoContent();
        $this->requestAs($admin,'GET',$api.'issues/'.$issue.'/')->assertOk()->assertJsonPath('name','参照用');
    }
}
