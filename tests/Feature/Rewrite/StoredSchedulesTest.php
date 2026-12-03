<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

final class StoredSchedulesTest extends NativeDatabaseTestCase
{
    public function test_artisan_runs_a_restored_clocked_job_once_with_all_browsers_closed(): void
    {
        $clock = DB::table('django_celery_beat_clockedschedule')->insertGetId(['clocked_time'=>now()->subMinute()]);
        $entry = DB::table('django_celery_beat_periodictask')->insertGetId(['name'=>'one-off API retention',
            'task'=>'plane.bgtasks.cleanup_task.delete_api_logs','args'=>'[]','kwargs'=>'{}','headers'=>'{}',
            'enabled'=>true,'description'=>'','one_off'=>true,'date_changed'=>now(),'total_run_count'=>0,'clocked_id'=>$clock]);
        $old = (string) Str::uuid();
        DB::table('api_activity_logs')->insert(['id'=>$old,'created_at'=>now()->subDays(15),'updated_at'=>now(),
            'token_identifier'=>'fixture','method'=>'GET','path'=>'/test','response_code'=>200]);
        $db = DB::connection()->getConfig();
        $env = ['PLANE_RUNTIME'=>'native','PLANE_STORAGE_PATH'=>config('plane.local_path'),'APP_KEY'=>config('app.key'),
            'DB_URL'=>'','DB_CONNECTION'=>$db['driver'],'DB_DATABASE'=>$db['database']];
        if ($db['driver'] === 'pgsql') {
            $env += ['DB_HOST'=>$db['host'],'DB_PORT'=>(string)$db['port'],'DB_USERNAME'=>$db['username'],'DB_PASSWORD'=>''];
        }
        foreach ([1,2] as $run) {
            $process = new Process([PHP_BINARY, 'artisan', 'schedule:run', '--no-interaction'], base_path(), $env);
            $process->mustRun();
        }
        $this->assertDatabaseHas('django_celery_beat_periodictask',['id'=>$entry,'enabled'=>false,'total_run_count'=>1]);
        $this->assertDatabaseMissing('api_activity_logs',['id'=>$old]);
    }

    public function test_local_scheduler_keeps_restored_disables_cron_timezone_and_one_off_intervals(): void
    {
        $this->travelTo(Carbon::parse('2026-06-20T15:00:00Z'));
        $cron=DB::table('django_celery_beat_crontabschedule')->insertGetId(['minute'=>'0','hour'=>'0','day_of_week'=>'*',
            'day_of_month'=>'*','month_of_year'=>'*','timezone'=>'Asia/Tokyo']);
        $interval=DB::table('django_celery_beat_intervalschedule')->insertGetId(['every'=>10,'period'=>'minutes']);
        $default=['description'=>'','date_changed'=>now(),'headers'=>'{}','kwargs'=>'{}','args'=>'[]','total_run_count'=>0,'one_off'=>false,'enabled'=>true];
        $table=DB::table('django_celery_beat_periodictask');
        $table->insert(['name'=>'check-every-day-to-delete-api-logs','task'=>'plane.bgtasks.cleanup_task.delete_api_logs','enabled'=>false,'crontab_id'=>$cron]+$default);
        $cronId=$table->insertGetId(['name'=>'check-every-five-minutes-to-unsnooze-intake-issues',
            'task'=>'plane.bgtasks.issue_automation_task.unsnooze_expired_intake_issues','crontab_id'=>$cron]+$default);
        $once=$table->insertGetId(['name'=>'custom-retention','task'=>'plane.bgtasks.cleanup_task.delete_webhook_logs',
            'interval_id'=>$interval,'last_run_at'=>now()->subMinutes(9),'one_off'=>true]+$default);
        $this->artisan('schedule:list')->assertSuccessful();
        $events=collect(app(Schedule::class)->events());
        self::assertFalse($events->contains(fn($e)=>str_contains($e->command??'','plane:prune-history api')));
        $local=$events->firstWhere('description','check-every-five-minutes-to-unsnooze-intake-issues');
        self::assertNotNull($local);
        self::assertSame('0 0 * * *',$local->expression);
        self::assertTrue($local->isDue(app()) && $local->filtersPass(app()));
        DB::table('django_celery_beat_periodictask')->where('id',$cronId)->update(['last_run_at'=>now()]);
        self::assertFalse($local->filtersPass(app()));
        $timer=$events->firstWhere('description','custom-retention');
        self::assertNotNull($timer);
        self::assertFalse($timer->filtersPass(app()));
        $this->travel(1)->minutes();
        self::assertTrue($timer->filtersPass(app()));
        // This is the same finish callback the scheduler invokes after the process exits.
        $timer->finish(app(),0);
        $this->assertDatabaseHas('django_celery_beat_periodictask',['id'=>$once,'enabled'=>false,'total_run_count'=>1]);
        self::assertFalse($timer->filtersPass(app()));
        $this->assertDatabaseHas('django_celery_beat_periodictask',['id'=>$cronId,'total_run_count'=>0]);
    }
}
