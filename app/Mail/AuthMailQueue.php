<?php

namespace App\Mail;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

final class AuthMailQueue
{
    public static function enqueue(array $data, ?DateTimeInterface $expiresAt = null): void
    {
        ksort($data);
        $id = hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), config('app.key'));
        $expiresAt ??= match ($data['kind']) {
            'magic', 'email-code' => now()->addMinutes(10),
            'reset' => now()->addHour(),
            'activated', 'deactivated', 'email-changed', 'webhook-deactivated' => null,
        };
        DB::transaction(function () use ($id, $data, $expiresAt): void {
            $ledger = DB::table('laravel_mail_deliveries');
            (clone $ledger)->where('expires_at', '<=', now())->delete();
            if ($ledger->insertOrIgnore(['id' => $id, 'state' => 'queued', 'expires_at' => $expiresAt])) {
                Queue::connection('database')->pushOn('auth-mail', new SendAuthMail($id, $data));
            }
        });
    }
}
