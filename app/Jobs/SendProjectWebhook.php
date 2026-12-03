<?php

namespace App\Jobs;

/** Older project receipts and serialized queue entries retain their original storage and job class. */
final class SendProjectWebhook extends SendWebhook
{
    public function __construct(private readonly string $receiptId, private readonly string $origin) {}

    public function handle(): void
    {
        $this->deliver('laravel_project_webhook_deliveries', $this->receiptId, $this->origin);
    }
}
