<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ReconcileAuthMail extends Command
{
    protected $signature = 'plane:auth-mail-reconcile {receipt} {outcome : accepted or undelivered}';
    protected $description = 'Record the SMTP administrator’s confirmed outcome for an uncertain auth message';

    public function handle(): int
    {
        $state = match ($this->argument('outcome')) {
            'accepted' => 'sent',
            'undelivered' => 'queued',
            default => null,
        };
        $id = $this->argument('receipt');
        if (!$state || !preg_match('/^[a-f0-9]{64}$/D', $id)) {
            $this->error('Supply the receipt ID and the confirmed outcome (accepted or undelivered).');
            return self::FAILURE;
        }
        $receipt = DB::table('laravel_mail_deliveries')->where('id', $id)->where('state', 'sending');
        $changed = DB::transaction(function () use ($state, $receipt): int {
            $current = (clone $receipt)->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
                ->lockForUpdate()->first();
            if (!$current) {
                return 0;
            }
            $expires = $current->expires_at ?? ($state === 'sent' ? now()->addDay() : null);
            return $receipt->update(['state' => $state, 'expires_at' => $expires]);
        });
        if (!$changed) {
            $this->error('No unexpired uncertain receipt matched.');
            return self::FAILURE;
        }
        $this->info($state === 'sent' ? 'Marked delivered.' : 'Marked undelivered. Retry the corresponding failed job.');
        return self::SUCCESS;
    }
}
