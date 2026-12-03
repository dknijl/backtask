<?php

namespace App\Http;

use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\Mail\AuthMailQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EmailChangeController
{
    public function issue(Request $request, MemberSession $session): JsonResponse
    {
        $input = $request->validate(['email' => 'required|email:rfc|max:255', 'queue_mail' => 'required|boolean']);
        return $this->issueFor($session, $input['email'], (bool) $input['queue_mail']);
    }

    public function issueFor(MemberSession $session, string $email, bool $queueMail): JsonResponse
    {
        return DB::transaction(function () use ($session, $email, $queueMail): JsonResponse {
            $user = $session->lockedUser();
            if (!$user) {
                return response()->json([], 401);
            }
            if ($user->email === $email || PlaneUser::where('email', $email)->exists()) {
                return response()->json(['error' => 'An account with this email already exists'], 400);
            }
            $code = (string) random_int(100000, 999999);
            $expiresAt = now()->addMinutes(10);
            $table = DB::table('laravel_email_changes');
            (clone $table)->where('expires_at', '<=', now()->timestamp)->delete();
            $table->updateOrInsert(['user_id' => $user->getKey(), 'target' => hash('sha256', $email)], [
                'challenge' => $this->tag($code), 'attempts' => 0, 'expires_at' => $expiresAt->timestamp,
                'account_tag' => $this->tag($user->email."\0".$user->getAuthPassword()),
            ]);
            if ($queueMail) {
                AuthMailQueue::enqueue(['kind' => 'email-code', 'to' => $email, 'code' => $code], $expiresAt);
                return response()->json([], 202);
            }
            return response()->json(['code' => $code]);
        });
    }

    public function consume(Request $request, MemberSession $session): JsonResponse
    {
        $input = $request->validate(['email' => 'required|email:rfc|max:255', 'code' => 'required|string',
            'queue_mail' => 'required|boolean']);
        return $this->consumeFor($session, $input['email'], $input['code'], (bool) $input['queue_mail']);
    }

    public function consumeFor(MemberSession $session, string $email, string $code, bool $queueMail): JsonResponse
    {
        try {
            return DB::transaction(function () use ($session, $email, $code, $queueMail): JsonResponse {
                $user = $session->lockedUser();
                if (!$user) {
                    return response()->json([], 401);
                }
                $table = DB::table('laravel_email_changes')->where('user_id', $user->getKey());
                $selected = (clone $table)->where('target', hash('sha256', $email));
                $proof = (clone $selected)->where('expires_at', '>', now()->timestamp)->lockForUpdate()->first();
                if (!$proof || !hash_equals($proof->account_tag, $this->tag($user->email."\0".$user->getAuthPassword()))) {
                    return response()->json(['error' => 'Verification code has expired or is invalid'], 400);
                }
                if (!hash_equals($proof->challenge, $this->tag($code))) {
                    if ($proof->attempts + 1 >= 5) {
                        $selected->delete();
                    } else {
                        $selected->increment('attempts');
                    }
                    return response()->json(['error' => 'Invalid verification code'], 400);
                }
                $old = $user->email;
                $user->forceFill(['email' => $email, 'is_email_verified' => true])->save();
                $table->delete();
                $session->revoke();
                if ($queueMail) {
                    $event = (string) Str::uuid();
                    foreach ([$old, $email] as $recipient) {
                        AuthMailQueue::enqueue(['kind' => 'email-changed', 'to' => $recipient, 'event' => $event]);
                    }
                }
                return response()->json(['old_email' => $old]);
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['error' => 'An account with this email already exists'], 400);
        }
    }

    private function tag(#[\SensitiveParameter] string $value): string
    {
        return hash_hmac('sha256', $value, config('app.key'));
    }
}
