<?php

namespace Tests\Feature\Rewrite;

final class BacktaskChartTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_chart_rejects_stale_state_or_dates_and_exports_only_the_current_filtered_project(): void
    {
        $owner=$this->actor('chart@example.test');
        $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Chart','slug'=>'chart'])->assertCreated();
        $base='/api/workspaces/chart/';
        $this->requestAs($owner,'PATCH',$base.'backtask-mode/',['enabled'=>true])->assertOk();
        $project=$this->requestAs($owner,'POST',$base.'projects/',['name'=>'Project','identifier'=>'CHT'])->json('id');
        $api=$base.'projects/'.$project.'/';
        $id=$this->requestAs($owner,'POST',$api.'issues/',['name'=>'=集計対象','start_date'=>'2026-12-03'])->json('id');
        $second=$this->requestAs($owner,'POST',$api.'issues/',['name'=>'別の課題'])->json();
        $first=$this->requestAs($owner,'GET',$api.'issues/'.$id.'/')->json();
        $order=['neighbour'=>$second['id'],'state'=>$first['state_id'],'rank'=>$first['sort_order'],'neighbour_rank'=>$second['sort_order']];
        $this->requestAs($owner,'PATCH',$api.'backtask-chart/'.$id.'/order/',$order)->assertOk();
        $this->requestAs($owner,'PATCH',$api.'backtask-chart/'.$id.'/order/',$order)->assertConflict();
        $this->requestAs($owner,'GET',$api.'issues/'.$id.'/')->assertJsonPath('state_id',$first['state_id']);

        $path=$api.'backtask-chart/'.$id.'/';
        $edit=['previous'=>['start_date'=>'2026-12-03','target_date'=>null],'changes'=>['start_date'=>'2026-12-07','target_date'=>'2026-12-09']];
        $this->requestAs($owner,'PATCH',$path,$edit)->assertOk()->assertJsonPath('target_date','2026-12-09');
        $this->requestAs($owner,'PATCH',$path,$edit)->assertConflict();
        $this->requestAs($owner,'PATCH',$path,['previous'=>$edit['changes'],'changes'=>$edit['previous']])->assertOk()->assertJsonPath('target_date',null);
        $csv=$this->requestAs($owner,'GET',$api.'backtask-chart/export/csv/?keyword='.urlencode('集計'))->assertOk();
        $body=file_get_contents($csv->baseResponse->getFile()->getPathname());
        $this->assertStringContainsString("'=集計対象",$body);
        $this->assertStringNotContainsString('別の課題',$body);
        $this->requestAs($owner,'GET',$api.'backtask-chart/export/print/?comments=1&keyword='.urlencode('集計'))->assertJsonCount(1,'rows')->assertJsonPath('rows.0.件名','=集計対象');
        $this->requestAs($owner,'GET',$api.'backtask-chart/export/xlsx/?keyword=empty')->assertOk()->assertDownload();
        $milestone=$this->requestAs($owner,'POST',$api.'backtask-attributes/versions/',['name'=>'Release','position'=>0,'start_date'=>'2026-12-01','due_date'=>'2026-12-07'])->json('id');
        $this->requestAs($owner,'PATCH',$api.'issues/'.$id.'/', ['milestone_ids'=>[$milestone]])->assertNoContent();
        $chart=$this->requestAs($owner,'GET',$api.'milestones/'.$milestone.'/burndown/')->assertOk()->assertJsonPath('total',1)->assertJsonCount(7,'points');
        $chart->assertJsonPath('points.0.day','2026-12-01')->assertJsonPath('points.6.ideal',0);
        $this->requestAs($owner,'PATCH',$base.'backtask-mode/',['enabled'=>false]);
        $this->requestAs($owner,'GET',$api.'backtask-chart/export/csv/')->assertNotFound();
    }
}
