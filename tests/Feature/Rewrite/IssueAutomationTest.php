<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class IssueAutomationTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    private function project(array $owner, string $name, array $settings = []): array
    {
        $value = $this->requestAs($owner, 'POST', '/api/workspaces/studio/projects/', $settings + [
            'name' => $name, 'identifier' => $name, 'intake_view' => true, 'timezone' => 'Asia/Tokyo',
        ])->assertCreated()->json();
        return [$value['id'], '/api/workspaces/studio/projects/'.$value['id'].'/'];
    }

    public function test_project_settings_only_automate_eligible_stale_issues_and_retries_preserve_activity(): void
    {
        $this->travelTo(Carbon::parse('2026-06-21T01:00:00Z'));
        $owner = $this->actor('owner@example.test');
        $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'studio','slug'=>'studio'])->assertCreated();
        [$p,$api] = $this->project($owner, 'Studio', ['close_in'=>1,'archive_in'=>2,'module_view'=>true]);
        [,$other] = $this->project($owner, 'Off');
        $states = collect($this->requestAs($owner,'GET',$api.'states/')->json());
        $cancelled = $states->firstWhere('group','cancelled')['id'];
        $done = $states->firstWhere('group','completed')['id'];
        $this->requestAs($owner,'PATCH',$api,['default_state'=>$cancelled])->assertOk();
        $issue = function ($path, $name, $age, $state = null) use ($owner) {
            $response = $this->requestAs($owner,'POST',$path.'issues/',array_filter(['name'=>$name,'state_id'=>$state]));
            $id=$response->assertCreated()->json('id');
            DB::table('issues')->where('id',$id)->update(['updated_at'=>now()->subDays($age)]);
            return $id;
        };
        $close=$issue($api,'Close at boundary',30);
        $archive=$issue($api,'Archive at boundary',60,$done);
        $recent=$issue($api,'Still active',29);
        $held=$issue($api,'Active module',61,$done);
        $off=$issue($other,'Unconfigured project',90);
        $module=$this->requestAs($owner,'POST',$api.'modules/',['name'=>'Still planning'])->assertCreated()->json('id');
        $this->requestAs($owner,'POST',$api.'modules/'.$module.'/issues/',['issues'=>[$held]])->assertCreated();
        DB::table('issues')->where('id',$held)->update(['updated_at'=>now()->subDays(61)]);
        foreach ([1,2] as $run) {
            $this->artisan('plane:automate-issues', ['operation'=>'projects'])->assertSuccessful();
        }
        $this->assertDatabaseHas('issues',['id'=>$close,'state_id'=>$cancelled,'archived_at'=>null]);
        $this->assertDatabaseHas('issues',['id'=>$archive,'archived_at'=>now()->toDateString()]);
        foreach ([$recent,$held,$off] as $id) {
            $this->assertDatabaseHas('issues',['id'=>$id,'archived_at'=>null]);
            self::assertFalse(DB::table('issue_activities')->where('issue_id',$id)->where('comment','like','Backtask %')->exists());
        }
        self::assertSame(2, DB::table('issue_activities')->where('project_id',$p)->where('comment','like','Backtask %')->count());
        $this->requestAs($owner,'GET',$api.'issues/'.$close.'/')->assertJsonPath('state_id',$cancelled);
        $this->requestAs($owner,'GET',$api.'archived-issues/')->assertJsonPath('results.0.id',$archive);
    }

    public function test_snooze_is_a_project_local_day_and_only_due_live_intakes_return_to_pending(): void
    {
        $this->travelTo(Carbon::parse('2026-06-20T10:00:00Z'));
        $actor = $this->actor('owner@example.test');
        $this->requestAs($actor,'POST','/api/workspaces/',['name'=>'studio','slug'=>'studio'])->assertCreated();
        [,$api] = $this->project($actor,'Studio');
        $queue=$api.'intake-issues/';
        $ids=[];
        foreach (['2026-06-21','2026-06-22'] as $day) {
            $id=$this->requestAs($actor,'POST',$queue,['issue'=>['name'=>$day]])->assertOk()->json('issue.id');
            $this->requestAs($actor,'PATCH',$queue.$id.'/', ['status'=>0,'snoozed_till'=>$day])->assertOk();
            $ids[]=$id;
        }
        $wake=DB::table('intake_issues')->where('issue_id',$ids[0])->value('snoozed_till');
        self::assertSame('2026-06-20T15:00:00Z',Carbon::parse($wake)->utc()->format('Y-m-d\TH:i:s\Z'));
        $this->travelTo(Carbon::parse('2026-06-20T14:59:59Z'));
        $this->artisan('plane:automate-issues',['operation'=>'intake'])->assertSuccessful();
        $this->assertDatabaseHas('intake_issues',['issue_id'=>$ids[0],'status'=>0]);
        $this->travelTo(Carbon::parse('2026-06-20T15:00:00Z'));
        $this->artisan('plane:automate-issues',['operation'=>'intake'])->assertSuccessful();
        $this->requestAs($actor,'GET',$queue)->assertJsonCount(1,'results')->assertJsonPath('results.0.issue.id',$ids[0])->assertJsonPath('results.0.snoozed_till',null);
        $this->assertDatabaseHas('intake_issues',['issue_id'=>$ids[1],'status'=>0]);
        $this->artisan('schedule:list')->assertSuccessful();
        $events=collect(app(Schedule::class)->events());
        foreach (['intake'=>'*/5 * * * *','projects'=>'0 1 * * *'] as $type=>$expression) {
            $matching=$events->filter(fn($event)=>str_contains($event->command??'', 'plane:automate-issues '.$type));
            self::assertCount(1,$matching);
            $event=$matching->first();
            self::assertSame($expression,$event?->expression);
            self::assertTrue($event->onOneServer);
        }
    }
}
