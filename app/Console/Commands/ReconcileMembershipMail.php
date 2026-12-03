<?php

namespace App\Console\Commands;

use App\Mail\MembershipMessage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ReconcileMembershipMail extends Command
{
    protected $signature = 'plane:membership-mail-reconcile {receipt} {outcome : accepted or undelivered}';
    protected $description = 'Record the relay’s confirmed outcome for an uncertain membership message';

    public function handle(): int
    {
        $id = $this->argument('receipt');
        $outcome = $this->argument('outcome');
        if (!Str::isUuid($id) || !in_array($outcome, ['accepted', 'undelivered'], true)) {
            $this->error('Supply a receipt UUID and the confirmed outcome (accepted or undelivered).');
            return self::FAILURE;
        }
        $matched = DB::transaction(function () use ($id, $outcome): bool {
            $rows = DB::table('laravel_membership_deliveries')->where('id', $id)->where('state', 'sending');
            $receipt = (clone $rows)->lockForUpdate()->first();
            if (!$receipt) {
                return false;
            }
            if ($outcome === 'accepted') {
                MembershipMessage::recordDelivery($receipt, MembershipMessage::resolve($receipt));
            } else {
                $rows->update(['state' => 'queued']);
            }
            return true;
        });
        if (!$matched) {
            $this->error('No uncertain membership delivery matched.');
            return self::FAILURE;
        }
        $this->info($outcome === 'accepted' ? 'Marked delivered.' : 'Marked undelivered. Retry the matching failed job.');
        return self::SUCCESS;
    }
}
