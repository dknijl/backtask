<?php

namespace App\Http;

use App\Mail\AuthMailQueue;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class MagicCodeController
{
    private const LIFETIME = 600;
    private const MAX_ISSUED = 4;
    private const MAX_ATTEMPTS = 5;

    private function challenge(Request $request): array
    {
        return $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'epoch' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
    }

    private function mailboxKey(string $email, string $epoch): string
    {
        return hash_hmac('sha256', $epoch.':'.$email, config('app.key'));
    }

    private function codeHash(string $key, string $code): string
    {
        return hash_hmac('sha256', $key.':'.$code, config('app.key'));
    }

    public function issue(Request $request): Response|JsonResponse
    {
        $challenge = $this->challenge($request);
        $driver = $request->validate(['mail_driver' => ['required', 'in:celery,laravel']])['mail_driver'];
        return $this->issueFor($challenge['email'], $challenge['epoch'], $driver);
    }

    public function issueFor(string $email, string $epoch, string $mail): Response|JsonResponse
    {
        $key = $this->mailboxKey($email, $epoch);
        $table = DB::table('laravel_magic_challenges')->where('mailbox_key', $key);

        return DB::transaction(function () use ($key, $table, $mail, $email): Response|JsonResponse {
            $now = now()->timestamp;
            DB::table('laravel_magic_challenges')->where('expires_at', '<=', $now)
                ->where('window_ends', '<=', $now)->delete();
            // Also lock an existing row during the upsert: a concurrent successful redemption can delete it.
            $table->upsert([['mailbox_key' => $key]], ['mailbox_key'], ['mailbox_key']);
            $row = (clone $table)->firstOrFail();
            $now = now()->timestamp;
            $issued = $row->window_ends > $now ? $row->issued : 0;
            if ($issued >= self::MAX_ISSUED) {
                return response('', 429);
            }
            $code = (string) random_int(10000000, 99999999);
            $expires = $now + self::LIFETIME;
            $table->update([
                'window_ends' => $issued === 0 ? $expires : $row->window_ends,
                'issued' => $issued + 1, 'expires_at' => $expires, 'attempts' => 0,
                'code_hash' => $this->codeHash($key, $code),
            ]);
            if ($mail === 'celery') {
                return response()->json(['code' => $code]);
            }
            AuthMailQueue::enqueue(['kind' => 'magic', 'to' => $email, 'code' => $code], Carbon::createFromTimestamp($expires));
            return response()->noContent(202);
        }, 3);
    }

    public function consume(Request $request): Response
    {
        $challenge = $this->challenge($request);
        return $this->consumeFor($challenge['email'], $challenge['epoch'], $request->input('code'));
    }

    public function consumeFor(string $email, string $epoch, mixed $code): Response
    {
        $key = $this->mailboxKey($email, $epoch);
        $table = DB::table('laravel_magic_challenges')->where('mailbox_key', $key);

        return DB::transaction(function () use ($table, $code): Response {
            $row = (clone $table)->lockForUpdate()->first();
            if (!$row || $row->code_hash === null || $row->expires_at <= now()->timestamp) {
                return response('', 410);
            }
            if (is_string($code) && strlen($code) === 8 && hash_equals($row->code_hash, $this->codeHash($row->mailbox_key, $code))) {
                $table->delete();
                return response()->noContent();
            }
            if ($row->attempts + 1 >= self::MAX_ATTEMPTS) {
                $table->update(['code_hash' => null]);
                return response('', 429);
            }
            $table->increment('attempts');
            return response('', 401);
        }, 3);
    }
}
