<?php

namespace App\Console\Commands;

use App\Mail\IssueDigest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReconcileIssueDigest extends Command
{
    protected $signature = 'plane:digest-mail-reconcile {receipt} {outcome : accepted or undelivered}';
    protected $description = 'Record the SMTP administrator’s confirmed outcome for an uncertain issue digest';

    public function handle(): int
    {
        $id = $this->argument('receipt');
        $outcome = $this->argument('outcome');
        if (!Str::isUuid($id) || !in_array($outcome, ['accepted', 'undelivered'], true)) {
            $this->error('Supply the receipt UUID and the confirmed relay outcome.');
            return self::FAILURE;
        }
        $changed = DB::transaction(function () use ($outcome, $id): bool {
            $rows = DB::table('laravel_digest_deliveries')->where('id', $id)->where('state', 'sending');
            if (!(clone $rows)->lockForUpdate()->first()) {
                return false;
            }
            if ($outcome === 'accepted') {
                IssueDigest::confirm($id);
            } else {
                $rows->update(['state' => 'queued']);
            }
            return true;
        });
        if (!$changed) {
            $this->error('No uncertain issue digest matched.');
            return self::FAILURE;
        }
        $this->info($outcome === 'accepted' ? 'Marked delivered.' : 'Marked undelivered. Retry the matching failed job.');
        return self::SUCCESS;
    }
}
