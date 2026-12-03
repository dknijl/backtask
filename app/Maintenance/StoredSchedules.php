<?php

namespace App\Maintenance;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use DateTimeZone;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class StoredSchedules
{
    /** Reference entry name, mapped Celery task, native command, and fresh-install cron (UTC). */
    private const ENTRIES = [
        ['five-minutes-to-send-email-notifications','email_notification_task.stack_email_notification','plane:publish-issue-digests','*/5 * * * *'],
        ['five-minutes-to-unsnooze-intake-issues','issue_automation_task.unsnooze_expired_intake_issues','plane:automate-issues intake','*/5 * * * *'],
        ['day-to-delete-hard-delete','deletion_task.hard_delete','plane:prune-trash','0 0 * * *'],
        ['day-to-archive-and-close','issue_automation_task.archive_and_close_old_issues','plane:automate-issues projects','0 1 * * *'],
        ['day-to-delete_exporter_history','exporter_expired_task.delete_old_s3_link','plane:prune-history exports','30 1 * * *'],
        ['day-to-delete-file-asset','file_asset_task.delete_unuploaded_file_asset','plane:prune-history uploads','0 2 * * *'],
        ['day-to-delete-api-logs','cleanup_task.delete_api_logs','plane:prune-history api','30 2 * * *'],
        ['day-to-delete-email-notification-logs','cleanup_task.delete_email_notification_logs','plane:prune-history email','45 2 * * *'],
        ['day-to-delete-page-versions','cleanup_task.delete_page_versions','plane:prune-history pages','0 3 * * *'],
        ['day-to-delete-issue-description-versions','cleanup_task.delete_issue_description_versions','plane:prune-history descriptions','15 3 * * *'],
        ['day-to-delete-webhook-logs','cleanup_task.delete_webhook_logs','plane:prune-history webhooks','30 3 * * *'],
        ['day-to-delete-exporter-history','exporter_expired_task.delete_old_s3_link','plane:prune-history exports','45 3 * * *'],
    ];

    public static function register(Schedule $schedule): void
    {
        $stored = collect();
        if (Schema::hasTable('django_celery_beat_periodictask')) {
            $stored = DB::table('django_celery_beat_periodictask as t')
                ->leftJoin('django_celery_beat_crontabschedule as c','c.id','=','t.crontab_id')
                ->leftJoin('django_celery_beat_intervalschedule as i','i.id','=','t.interval_id')
                ->leftJoin('django_celery_beat_clockedschedule as d','d.id','=','t.clocked_id')
                ->select('t.*','c.minute','c.hour','c.day_of_week','c.day_of_month','c.month_of_year','c.timezone',
                    'i.every','i.period','d.clocked_time')->get()->keyBy('name');
        }
        $commands = [];
        foreach (self::ENTRIES as [$suffix,$task,$command,$expression]) {
            if ($command === 'plane:publish-issue-digests' && config('plane.notification_driver') !== 'laravel') continue;
            $name = 'check-every-'.$suffix;
            $commands['plane.bgtasks.'.$task] = $command;
            if (!$stored->has($name)) {
                $schedule->command($command)->cron($expression)->timezone('UTC')->name($name)->onOneServer()->withoutOverlapping();
            }
        }
        foreach ($stored as $row) {
            // Accept only known zero-argument Plane tasks. Never interpolate executable text from adopted data.
            if (!$row->enabled) continue;
            $rule = self::rule($row);
            if (!isset($commands[$row->task]) || !$rule || json_decode($row->args, true) !== [] || json_decode($row->kwargs, true) !== []) {
                Log::warning('Unsupported stored Plane schedule', ['id'=>$row->id]);
                continue;
            }
            [$expression, $timezone, $interval] = $rule;
            $event = $schedule->command($commands[$row->task])->name($row->name)->cron($expression)->timezone($timezone)
                ->createMutexNameUsing('plane-stored-schedule-'.$row->id)->onOneServer()->withoutOverlapping();
            if ($interval !== null && $interval < 60) $event->everySecond();
            $event->when(fn () => self::ready($row, $interval));
            $event->onSuccess(function () use ($row) {
                $change = ['last_run_at'=>now('UTC'),'total_run_count'=>DB::raw('total_run_count + 1')];
                if ($row->one_off) $change['enabled'] = false;
                DB::table('django_celery_beat_periodictask')->where('id',$row->id)->where('enabled',true)->update($change);
            });
        }
    }

    private static function rule(object $row): ?array
    {
        if ($row->crontab_id) {
            $expression = implode(' ', [$row->minute,$row->hour,$row->day_of_month,$row->month_of_year,$row->day_of_week]);
            if (!CronExpression::isValidExpression($expression) || !in_array($row->timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) return null;
            return [$expression, $row->timezone, null];
        }
        if ($row->clocked_id && $row->one_off) return ['* * * * *', 'UTC', null];
        $unit = ['days'=>86400,'hours'=>3600,'minutes'=>60,'seconds'=>1,'microseconds'=>0.000001][$row->period] ?? 0;
        $duration = $unit * $row->every;
        $seconds = (int)$duration;
        return $row->interval_id && $seconds > 0 && $duration == $seconds ? ['* * * * *', 'UTC', $seconds] : null;
    }

    private static function ready(object $row, ?int $interval): bool
    {
        $live = DB::table('django_celery_beat_periodictask')->where('id',$row->id)->where('enabled',true)->first();
        if (!$live || ($live->one_off && $live->total_run_count > 0)) return false;
        $now = CarbonImmutable::now('UTC');
        if (($live->start_time && $now->lt($live->start_time)) || ($live->expires && $now->gte($live->expires))) return false;
        if ($row->clocked_id) return $now->gte($row->clocked_time);
        if ($interval !== null) return $now->gte(CarbonImmutable::parse($live->last_run_at ?? $live->date_changed)->addSeconds($interval));
        if ($live->last_run_at && $now->startOfMinute()->lte(CarbonImmutable::parse($live->last_run_at))) return false;
        // Celery requires both day-of-week and day-of-month to match. UNIX cron combines them with OR.
        $local = $now->setTimezone($row->timezone);
        return (new CronExpression('* * '.$row->day_of_month.' * *'))->isDue($local, $row->timezone)
            && (new CronExpression('* * * * '.$row->day_of_week))->isDue($local, $row->timezone);
    }
}
