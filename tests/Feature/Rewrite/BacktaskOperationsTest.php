<?php

namespace Tests\Feature\Rewrite;

use App\Backtask\Operations;
use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class BacktaskOperationsTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_publication_period_admin_audit_csv_policy_and_scoped_storage(): void
    {
        $admin=$this->actor('ops-owner@example.test');
        $member=$this->actor('ops-member@example.test');
        $workspace=$this->requestAs($admin,'POST','/api/workspaces/',['name'=>'Studio','slug'=>'ops-test'])->assertCreated()->json('id');
        Workspaces::addMember($workspace,$member[0],15,$admin[0]);
        $base='/api/workspaces/ops-test/backtask-operations/';
        $this->requestAs($admin,'PATCH','/api/workspaces/ops-test/backtask-mode/',['enabled'=>false])->assertOk();
        $this->requestAs($admin,'GET',$base.'announcements/')->assertNotFound();
        $this->requestAs($admin,'PATCH','/api/workspaces/ops-test/backtask-mode/',['enabled'=>true])->assertOk();
        $in=['title'=>'定期保守','body'=>'予定の確認','published'=>true,'starts_at'=>'2026-03-31T23:00:00+09:00','ends_at'=>'2026-04-02T00:00:00+09:00'];
        $this->requestAs($member,'POST',$base.'announcements/',$in)->assertForbidden();
        $id=$this->requestAs($admin,'POST',$base.'announcements/',$in)->assertCreated()->json('id');
        $this->travelTo(CarbonImmutable::parse('2026-03-31T13:59:59Z'));
        $this->requestAs($member,'GET',$base.'announcements/')->assertExactJson([]);
        $this->travelTo(CarbonImmutable::parse('2026-03-31T14:00:00Z'));
        $this->requestAs($member,'GET',$base.'announcements/')->assertJsonPath('0.id',$id);
        $this->travelTo(CarbonImmutable::parse('2026-04-01T15:00:00Z'));
        $this->requestAs($member,'GET',$base.'announcements/')->assertExactJson([]);
        $this->travelBack();
        $this->requestAs($member,'GET',$base.'announcements/?manage=1')->assertForbidden();
        $this->requestAs($admin,'PATCH',$base.'announcements/'.$id,$in+[])->assertOk();
        $this->requestAs($member,'GET',$base.'audit/')->assertForbidden();
        $this->requestAs($admin,'GET',$base.'audit/?result=failure&actor='.$member[0])->assertJsonPath('data.0.status',403);
        $csv=$this->requestAs($admin,'GET',$base.'audit/?format=csv&result=success')->assertOk()->streamedContent();
        self::assertStringContainsString($id,$csv);self::assertStringNotContainsString('予定の確認',$csv);
        $policy=['digest_enabled'=>false,'workdays'=>[1,2,3,4],'holidays'=>['2026-12-24']];
        $this->requestAs($member,'PATCH',$base.'policy/',$policy)->assertForbidden();
        $this->requestAs($admin,'PATCH',$base.'policy/',$policy)->assertOk()->assertJsonPath('holidays.0','2026-12-24');
        self::assertFalse(Operations::acceptsDigest($workspace));
        $this->requestAs($admin,'GET',$base.'storage/')->assertOk()->assertJsonPath('total',0);
        $this->requestAs($member,'GET',$base.'storage/')->assertForbidden();
        $in['published']=false;
        $this->requestAs($admin,'PATCH',$base.'announcements/'.$id,$in)->assertOk();
        $this->requestAs($admin,'GET',$base.'announcements/?manage=1')->assertJsonPath('0.title','定期保守');
        $this->requestAs($admin,'DELETE',$base.'announcements/'.$id)->assertNoContent();
    }

    public function test_calendar_all_day_month_boundary_rotation_and_revocation(): void
    {
        $admin=$this->actor('calendar-admin@example.test');
        $member=$this->actor('calendar-member@example.test');
        $ws=$this->requestAs($admin,'POST','/api/workspaces/',['name'=>'Calendar','slug'=>'cal-test'])->assertCreated()->json('id');
        Workspaces::addMember($ws,$member[0],15,$admin[0]);
        $workspace='/api/workspaces/cal-test/';
        $project=$this->requestAs($admin,'POST',$workspace.'projects/',['name'=>'Plan','identifier'=>'PLAN','cycle_view'=>true])->assertCreated()->json('id');
        Projects::addMember($ws,$project,$member[0],15,$admin[0]);
        $this->requestAs($admin,'PATCH',$workspace.'backtask-mode/',['enabled'=>true])->assertOk();
        $api=$workspace.'backtask-operations/calendar/';
        $this->requestAs($member,'GET',$api)->assertJsonPath('url',null);
        $issue=$this->requestAs($admin,'POST',$workspace.'projects/'.$project.'/issues/',['name'=>"締切,月末",'target_date'=>'2028-02-29','assignee_ids'=>[$member[0]]])->assertCreated()->json('id');
        DB::table('backtask_versions')->insert(['id'=>(string) \Illuminate\Support\Str::uuid(),'project_id'=>$project,'name'=>'リリース','due_date'=>'2028-03-01']);
        $url=$this->requestAs($member,'POST',$api)->assertOk()->json('url');
        $body=$this->get($url)->assertOk()->getContent();
        foreach (["DTSTART;VALUE=DATE:20280229\r\n","DTEND;VALUE=DATE:20280301\r\n",'締切\\,月末','リリース',$issue] as $text) self::assertStringContainsString($text,$body);
        $next=$this->requestAs($member,'POST',$api)->assertOk()->json('url');
        self::assertNotSame($url,$next);
        $this->get($url)->assertNotFound();
        DB::table('project_members')->where('project_id',$project)->where('member_id',$member[0])->update(['is_active'=>false]);
        $this->get($next)->assertOk()->assertDontSee($issue);
        $this->requestAs($member,'DELETE',$api)->assertOk()->assertJsonPath('url',null);
        $this->get($next)->assertNotFound();
    }
}
