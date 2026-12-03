<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class PruneHistory extends Command
{
    protected $signature = 'plane:prune-history {kind : api, email, pages, descriptions, webhooks, uploads, or exports}';
    protected $description = 'Apply Plane log retention or keep the most recent 20 versions of each document';

    public function handle(): int
    {
        if (config('plane.runtime') !== 'native') {
            $this->error('This command requires the native Plane runtime.');
            return self::FAILURE;
        }
        $kind = $this->argument('kind');
        if ($kind === 'exports') {
            \App\Exports\ExportFiles::prune();
            return self::SUCCESS;
        }
        if ($kind === 'uploads') {
            $now = now('UTC');
            $stale = DB::table('file_assets')->where('is_uploaded', false)->whereNull('deleted_at')
                ->where('created_at', '<', $now->copy()->subDays(config('plane.unuploaded_asset_days')));
            // The reference soft-deletes unfinished upload rows. Other records may share a storage key.
            $count = $stale->update(['deleted_at'=>$now,'is_deleted'=>true,'updated_at'=>$now]);
            $this->info("Expired {$count} unfinished uploads.");
            return self::SUCCESS;
        }
        $log = match ($kind) {
            'api' => ['api_activity_logs', 'created_at', 'api_log_retention_days'],
            'email' => ['email_notification_logs', 'sent_at', 'digest_retention_days'],
            'webhooks' => ['webhook_logs', 'created_at', 'webhook_log_retention_days'],
            default => null,
        };
        if ($log) {
            [$table, $column, $setting] = $log;
            $cutoff = now('UTC')->subDays(config('plane.'.$setting));
            $candidates = DB::table($table)->where($column, '<=', $cutoff)->select('id')->orderBy($column);
        } elseif ($kind === 'pages' || $kind === 'descriptions') {
            [$table, $parent] = $kind === 'pages' ? ['page_versions', 'page_id'] : ['issue_description_versions', 'issue_id'];
            $ranked = DB::table($table)->select('id')->selectRaw(
                "row_number() over (partition by $parent order by created_at desc, id desc) as version_rank"
            );
            $candidates = DB::query()->fromSub($ranked, 'ranked')->where('version_rank', '>', 20)->select('id');
        } else {
            $this->error('Choose a retention category from the command help.');
            return self::INVALID;
        }
        $removed = $this->deleteCandidates($table, $candidates);
        $this->info("Removed {$removed} records.");
        return self::SUCCESS;
    }

    private function deleteCandidates(string $table, Builder $candidates): int
    {
        $total = 0;
        do {
            // Check eligibility and remove one bounded batch in the same statement.
            $removed = DB::table($table)->whereIn('id', (clone $candidates)->limit(500))->delete();
            $total += $removed;
        } while ($removed === 500);
        return $total;
    }
}
