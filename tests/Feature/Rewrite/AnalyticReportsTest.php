<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;
use App\Personal\MailAnalyticReport;
use App\Personal\WorkspaceData;
use App\Personal\AnalyticPlot;

final class AnalyticReportsTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_saved_and_ad_hoc_reports_aggregate_only_the_current_members_visible_work(): void
    {
        $admin=$this->actor('lead@example.test');
        $member=$this->actor('teammate@example.test');
        $ws=$this->requestAs($admin,'POST','/api/workspaces/',['slug'=>'analysis','name'=>'Analysis'])->assertCreated()->json('id');
        Workspaces::addMember($ws,$member[0],15,$admin[0]);
        $base='/api/workspaces/analysis/';
        $project=$this->requestAs($admin,'POST',$base.'projects/',['identifier'=>'TEST','name'=>'Report project','network'=>0])->assertCreated()->json('id');
        $projectBase=$base.'projects/'.$project.'/';
        $issue=$this->requestAs($admin,'POST',$projectBase.'issues/',['name'=>'狭い範囲','priority'=>'high','assignee_ids'=>[$admin[0]]])->assertCreated()->json();
        $params=['x_axis'=>'priority','y_axis'=>'issue_count','segment'=>'state__group','priority'=>['high'],'project'=>[$project]];
        $this->requestAs($admin,'GET',$base.'analytics/')->assertBadRequest()->assertJsonStructure(['error']);
        $this->requestAs($admin,'GET',$base.'analytics/?x_axis=priority&y_axis=issue_count&segment=priority')->assertBadRequest();
        $this->requestAs($admin,'GET',$base.'analytics/?x_axis=state_id&y_axis=issue_count&priority=high')->assertOk()
            ->assertJsonPath('total',1)->assertJsonPath('extras.state_details.0.state_id',$issue['state_id']);
        $this->requestAs($admin,'GET',$base.'analytics/?x_axis=priority&y_axis=issue_count&assignees=None')->assertOk()->assertJsonPath('total',0);
        $this->requestAs($admin,'GET',$base.'analytics/?x_axis=priority&y_axis=issue_count&module=None')->assertOk()->assertJsonPath('total',1);
        $path=$base.'analytic-view/';
        $id=$this->requestAs($member,'POST',$path,['name'=>'共有レポート','query_dict'=>$params])->assertCreated()
            ->assertJsonPath('workspace',$ws)->assertJsonPath('query.priority__in.0','high')->json('id');
        $this->requestAs($admin,'GET',$path)->assertOk()->assertJsonPath('0.id',$id);
        $this->requestAs($admin,'PATCH',$path.$id.'/', ['description'=>'日本語'])->assertOk()->assertJsonPath('description','日本語');
        $this->requestAs($admin,'GET',$base.'saved-analytic-view/'.$id.'/?segment=state__group')->assertOk()
            ->assertJsonPath('distribution.high.0.count',1)->assertJsonPath('distribution.high.0.segment','backlog');
        $this->requestAs($member,'GET',$base.'saved-analytic-view/'.$id.'/')->assertOk()->assertJsonPath('total',0);
        DB::table('analytic_views')->where('id',$id)->update(['query'=>json_encode(['priority__in'=>['low']])]);
        $this->requestAs($admin,'GET',$base.'saved-analytic-view/'.$id.'/')->assertOk()->assertJsonPath('total',0);
        $this->requestAs($admin,'GET',$base.'default-analytics/')->assertOk()->assertJsonPath('open_issues',1)->assertJsonPath('total_issues_classified.0.state_group','backlog');
        $this->requestAs($admin,'POST',$base.'export-analytics/',$params)->assertOk()->assertJsonPath('message','Once the export is ready it will be emailed to you at lead@example.test');
        $this->assertDatabaseHas('laravel_mail_jobs',['queue'=>'domain']);
        $scope=new WorkspaceData((object)['id'=>$ws,'role'=>20],$admin[0]);
        foreach (['state_id','state__group','labels__id','assignees__id','estimate_point__value','issue_cycle__cycle_id','issue_module__module_id','priority','start_date','target_date','created_at','completed_at'] as $axis) {
            $report=AnalyticPlot::build($scope,['x_axis'=>$axis,'y_axis'=>'estimate']);
            $this->assertSame(1,$report['total']);
        }
        $report=AnalyticPlot::build($scope,$params);
        $csv=MailAnalyticReport::csv($report,$params);
        $this->assertSame(['Priority','Issue Count','backlog'],str_getcsv(strtok($csv,"\n"), ',', '"', ''));
        $this->assertStringContainsString('high,1,1',$csv);
        if ($port=getenv('PLANE_TEST_ANALYSIS_SMTP_PORT')) {
            config(['plane_mail.use_instance_settings'=>false,'plane_mail.defaults.EMAIL_HOST'=>'127.0.0.1','plane_mail.defaults.EMAIL_PORT'=>(int)$port,
                'plane_mail.defaults.EMAIL_USE_TLS'=>'0','plane_mail.defaults.EMAIL_USE_SSL'=>'0']);
            $this->artisan('queue:work',['connection'=>'database','--queue'=>'domain','--stop-when-empty'=>true,'--sleep'=>0])->assertSuccessful();
            $this->assertDatabaseCount('laravel_mail_failed_jobs',0);
        }
        $this->requestAs($admin,'GET','/api/users/me/activities/?per_page=10')->assertOk()->assertJsonPath('results.0.actor_detail.id',$admin[0]);
        $csvUrl=$base.'user-activity/'.$admin[0].'/export/';
        $this->requestAs($admin,'POST',$csvUrl)->assertBadRequest();
        $export=$this->requestAs($admin,'POST',$csvUrl,['date'=>now()->utc()->toDateString()])->assertOk();
        $this->assertStringContainsString('TEST - 1',$export->streamedContent());
        $private=$this->requestAs($member,'POST',$csvUrl,['date'=>now()->utc()->toDateString()])->assertOk();
        $this->assertStringNotContainsString('TEST - 1',$private->streamedContent());
        $this->requestAs($admin,'DELETE',$path.$id.'/')->assertNoContent();
        $this->requestAs($admin,'GET',$path.$id.'/')->assertNotFound();
        DB::table('workspace_members')->where('workspace_id',$ws)->where('member_id',$member[0])->update(['role'=>5]);
        $this->requestAs($member,'GET',$path)->assertForbidden();
        $this->requestAs($member,'GET',$base.'default-analytics/')->assertOk()->assertJsonPath('total_issues',0);
    }
}
