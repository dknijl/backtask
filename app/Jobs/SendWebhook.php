<?php

namespace App\Jobs;

use App\Mail\AuthMailQueue;
use App\Webhooks\PinnedWebhook;
use App\Webhooks\WebhookReceipt;
use App\Webhooks\DomainWebhooks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class SendWebhook implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 6;
    public array $backoff = [600, 1200, 2400, 4800, 9600];

    public function __construct(private readonly string $receiptId) {}

    public function handle(): void
    {
        $this->deliver('laravel_domain_webhook_deliveries', $this->receiptId);
    }

    protected function deliver(string $table, string $id, ?string $origin = null): void
    {
        if (!WebhookReceipt::exclusive($id, fn () => $this->attemptDelivery($table, $id, $origin))) {
            $this->release(3);
        }
    }

    private function attemptDelivery(string $table, string $id, ?string $origin): void
    {
        $receipts = DB::table($table)->where('id', $id);
        $receipt = (clone $receipts)->first();
        if (!$receipt) {
            return;
        }
        if (in_array($receipt->state, ['sending', 'uncertain'], true)) {
            $this->fail(new RuntimeException("Reconcile webhook delivery {$id} with the receiver."));
            return;
        }
        if ($receipt->state !== 'queued') {
            return;
        }
        $payload = json_decode($receipt->payload, flags: JSON_THROW_ON_ERROR);
        $origin ??= $receipt->origin;
        $hook = DB::table('webhooks')->where('id', $receipt->webhook_id)->where('workspace_id', $payload->workspace_id)
            ->whereNull('deleted_at')->where('is_active', true)->when($payload->event === 'ping', fn($q) => $q->where('version', \App\Webhooks\ProjectHookScope::VERSION),
                fn($q) => $q->where(DomainWebhooks::subscription($payload->event), true))->first();
        $queued = (clone $receipts)->where('state', 'queued');
        if (!$hook || !\App\Webhooks\ProjectHookScope::canDeliver($hook)) {
            $queued->update(['state' => 'obsolete']);
            return;
        }
        $headers = ['Content-Type' => 'application/json', 'User-Agent' => 'Autopilot',
            'X-Plane-Delivery' => $receipt->id, 'X-Plane-Event' => $payload->event];
        if (!empty($hook->secret_key)) {
            $headers['X-Plane-Signature'] = hash_hmac('sha256', $receipt->payload, $hook->secret_key);
        }
        if (!$queued->update(['state' => 'sending'])) {
            return;
        }
        try {
            $destination = PinnedWebhook::resolve($hook->url, config('webhooks.allowed_hosts'), config('webhooks.allowed_ips'));
            $result = $destination->post($receipt->payload, $headers);
            $safeRetry = $result['errno'] === CURLE_COULDNT_CONNECT;
            $status = $result['status'] ?: 500;
            $state = match (true) {
                $safeRetry => $this->attempts() < $this->tries ? 'queued' : 'failed',
                $result['errno'] !== 0 => 'uncertain',
                $status < 200 || $status >= 300 => 'rejected',
                default => 'sent',
            };
        } catch (InvalidArgumentException $e) {
            $result = ['headers' => [], 'response' => 'Webhook URL rejected.'];
            $status = 400;
            $state = 'rejected';
        }
        DB::transaction(function () use ($receipts, $state, $hook, $payload, $receipt, $headers, $result, $status, $origin): void {
            $receipts->update(['state' => $state]);
            $private = $hook->version === \App\Webhooks\ProjectHookScope::VERSION;
            DB::table('webhook_logs')->insert([
                'id' => (string) Str::uuid(), 'workspace_id' => $hook->workspace_id, 'webhook' => $hook->id,
                'event_type' => $payload->event, 'request_method' => $payload->action, 'request_headers' => $private ? null : json_encode($headers, JSON_THROW_ON_ERROR),
                'request_body' => $private ? null : $receipt->payload, 'response_status' => (string) $status,
                'response_headers' => $private ? null : json_encode($result['headers'], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'response_body' => $private ? null : str_replace("\0", '', $result['response']),
                'retry_count' => $this->attempts() - 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            if ($state === 'failed') {
                DB::table('webhooks')->where('id', $hook->id)->update(['is_active' => false]);
                $email = DB::table('users')->where('id', $hook->created_by_id)->value('email');
                if ($email) {
                    AuthMailQueue::enqueue(['kind' => 'webhook-deactivated', 'to' => $email, 'event' => $receipt->id,
                        'site' => rtrim($origin, '/').'/'.rawurlencode($payload->workspace_slug).'/settings/webhooks/'.$hook->id]);
                }
            }
        });
        if ($state === 'queued') {
            throw new RuntimeException("Could not connect for webhook delivery {$id}.");
        }
        if ($state === 'uncertain') {
            $this->fail(new RuntimeException("Reconcile webhook delivery {$id} with the receiver."));
        }
    }
}
