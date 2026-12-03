<?php

namespace App\Console\Commands;

use App\Mail\SendIssueDigest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

final class PublishIssueDigests extends Command
{
    protected $signature = 'plane:publish-issue-digests';
    protected $description = 'Group pending issue activity into one digest per work item and recipient';

    public function handle(): int
    {
        if (config('plane.notification_driver') !== 'laravel') {
            return self::SUCCESS;
        }
        $native=config('plane.runtime')==='native';
        if ($native && !\App\Instance\Settings::read(['EMAIL_HOST'=>config('plane_mail.defaults.EMAIL_HOST')])['EMAIL_HOST']) {
            return self::SUCCESS;
        }
        $cutoff = now()->utc();
        DB::table('laravel_digest_deliveries')->where('finished_at', '<=', $cutoff->copy()->subDays(config('plane.digest_retention_days')))->delete();
        $pending = DB::table('email_notification_logs')->whereNull('processed_at')->whereNull('sent_at')
            ->whereNull('deleted_at')->where('entity_name', 'issue')->whereNotNull('entity_identifier')->where('created_at', '<=', $cutoff->format('Y-m-d H:i:s.u'));
        if ($native) {
            // Due periods follow UTC boundaries and also catch up logs after a restart.
            $pending->where(function ($due) use ($cutoff) {
                $preferences=fn ($minutes) => DB::table('plane_digest_preferences')->select('user_id')->whereIn('minutes',$minutes);
                $due->whereNotIn('receiver_id',$preferences([60,1440]))
                    ->orWhere(fn ($q) => $q->whereIn('receiver_id',$preferences([60]))
                        ->where('created_at','<',$cutoff->copy()->startOfHour()))
                    ->orWhere(fn ($q) => $q->whereIn('receiver_id',$preferences([1440]))
                        ->where('created_at','<',$cutoff->copy()->startOfDay()));
            });
        }
        do {
            $groups = (clone $pending)->select('receiver_id', 'entity_identifier')->distinct()
                ->orderBy('receiver_id')->orderBy('entity_identifier')->limit(100)->get();
            foreach ($groups as $group) {
                DB::transaction(function () use ($pending, $group, $cutoff): void {
                    $logs = (clone $pending)->where('receiver_id', $group->receiver_id)
                        ->where('entity_identifier', $group->entity_identifier);
                    $ids = (clone $logs)->orderBy('id')->lockForUpdate()->pluck('id');
                    if ($ids->isEmpty()) {
                        return;
                    }
                    $id = (string) Str::uuid();
                    DB::table('laravel_digest_deliveries')->insert([
                        'id' => $id, 'receiver_id' => $group->receiver_id, 'issue_id' => $group->entity_identifier,
                    ]);
                    foreach ($ids->chunk(500) as $chunk) {
                        DB::table('laravel_digest_items')->insert($chunk->map(fn ($log) => ['digest_id' => $id, 'log_id' => $log])->values()->all());
                        (clone $logs)->whereIn('id', $chunk)->update(['processed_at' => $cutoff]);
                    }
                    Queue::connection('database')->pushOn('digest-mail', new SendIssueDigest($id));
                }, 3);
            }
        } while ($groups->count() === 100);

        return self::SUCCESS;
    }
}
