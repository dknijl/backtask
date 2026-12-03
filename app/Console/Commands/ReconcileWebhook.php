<?php

namespace App\Console\Commands;

use App\Jobs\SendProjectWebhook;
use App\Jobs\SendWebhook;
use App\Webhooks\WebhookReceipt;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

final class ReconcileWebhook extends Command
{
    protected $signature = 'plane:webhook-reconcile {receipt} {outcome : accepted or undelivered}';
    protected $description = 'Record a receiver-confirmed outcome and replay an undelivered webhook with its original delivery ID';

    public function handle(): int
    {
        $id = $this->argument('receipt');
        $outcome = $this->argument('outcome');
        if (!Str::isUuid($id) || !in_array($outcome, ['accepted', 'undelivered'], true)) {
            $this->error('Specify the delivery UUID and a receiver-confirmed accepted or undelivered outcome.');
            return self::FAILURE;
        }
        $changed = false;
        $available = WebhookReceipt::exclusive($id, function () use ($id, $outcome, &$changed): void {
            DB::transaction(function () use ($id, $outcome, &$changed): void {
                foreach (['laravel_domain_webhook_deliveries', 'laravel_project_webhook_deliveries'] as $table) {
                    $receipt = DB::table($table)->where('id', $id)->whereIn('state', ['sending', 'uncertain', 'rejected', 'failed']);
                    if (!$receipt->update(['state' => $outcome === 'accepted' ? 'sent' : 'queued'])) {
                        continue;
                    }
                    if ($outcome === 'undelivered') {
                        $job = $table === 'laravel_domain_webhook_deliveries'
                            ? new SendWebhook($id) : new SendProjectWebhook($id, config('instance.oauth_origin'));
                        Queue::connection('database')->pushOn('domain', $job);
                    }
                    $changed = true;
                    return;
                }
            });
        });
        if (!$available || !$changed) {
            $this->error($available ? 'No receipt was awaiting reconciliation.' : 'The worker is still delivering this receipt.');
            return self::FAILURE;
        }
        $this->info($outcome === 'accepted' ? 'Recorded the confirmed delivery.' : 'Queued the confirmed undelivered event for replay.');
        return self::SUCCESS;
    }
}
