<?php

namespace App\Console\Commands;

use App\Database\DatabaseCheckpoint;
use App\Webhooks\ProjectHookScope;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DjangoHandoff extends Command
{
    protected $signature = 'plane:django-handoff';
    protected $description = 'Read native delivery and access records before handing this PostgreSQL installation to the retained Django release';

    public function handle(DatabaseCheckpoint $checkpoint): int
    {
        $db = DB::connection();
        if ($db->getDriverName() !== 'pgsql' || $checkpoint->inspect($db) !== 'native'
            || !$db->getSchemaBuilder()->hasColumn('workspace_member_invites', 'expires_at')) {
            $this->error('This handoff check requires the adopted native PostgreSQL schema.');
            return self::FAILURE;
        }

        $counts = [];
        foreach (['workspace_member_invites', 'project_member_invites'] as $table) {
            // The retained invite query cannot enforce a future deadline or reject an already expired grant.
            $counts[$table.' with a native deadline'] = $db->table($table)->whereNull('deleted_at')
                ->whereNull('responded_at')->whereNotNull('expires_at')->count();
        }
        // Django's event producer selects active webhooks by workspace, without the native project predicate.
        $counts['Active project-only webhooks'] = $db->table('webhooks')->where('version', ProjectHookScope::VERSION)
            ->whereNull('deleted_at')->where('is_active', true)->count();
        $counts['Queued or reserved native jobs'] = $db->table('laravel_mail_jobs')->count();
        $counts['Unpublished account notices'] = $db->table('laravel_account_notices')->count();
        foreach (['laravel_membership_deliveries', 'laravel_mail_deliveries', 'laravel_digest_deliveries',
            'laravel_project_webhook_deliveries', 'laravel_domain_webhook_deliveries', 'backtask_wiki_deliveries'] as $table) {
            $counts[$table.' awaiting a confirmed outcome'] = $db->table($table)
                ->whereIn('state', ['pending', 'queued', 'sending', 'uncertain'])->count();
        }
        if (config('filesystems.disks.assets.driver') === 'local') {
            $counts['Uploaded objects requiring the historical S3 disk'] = $db->table('file_assets')->whereNull('deleted_at')
                ->where('is_deleted', false)->where('is_uploaded', true)->count();
        }

        $pending = array_filter($counts);
        if ($pending) {
            $this->table(['Handoff item', 'Count'], collect($pending)->map(fn ($value, $key) => [$key, $value])->values());
            $this->error('Resolve these items while native operators still have access. See docs/rewrite-inventory/operations-work.md (OPS-10).');
            return self::FAILURE;
        }
        $this->info('Checked native delivery receipts, invitation deadlines, project webhook scope and object-storage mode.');
        return self::SUCCESS;
    }
}
