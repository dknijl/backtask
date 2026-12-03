<?php

namespace App\Http;

use App\Auth\DjangoPassword;
use App\Auth\PlaneUser;
use App\Mail\AuthMailQueue;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class PasswordRecoveryController
{
    public function issueFor(string $id, string $email, string $site): JsonResponse
    {
        return DB::transaction(function () use ($id, $email, $site): JsonResponse {
            $user = PlaneUser::whereKey($id)->lockForUpdate()->first();
            if (!$this->eligible($user) || $user->email !== $email) {
                return response()->json([], 401);
            }
            $table = DB::table('laravel_password_reset_tokens');
            $previous = $table->where('user_id', $id)->lockForUpdate()->first();
            $now = now()->timestamp;
            $tag = $this->accountTag($user);
            $reusable = $previous && $previous->expires_at > $now && hash_equals($previous->account_tag, $tag);
            if ($reusable && $previous->pending_nonce === null && $previous->issued_at > $now - 60) {
                return response()->json([], 429);
            }

            // Honor an outstanding challenge imported from an earlier installation.
            $pending = $reusable && $previous->pending_nonce !== null;
            $nonce = $pending ? $previous->pending_nonce : bin2hex(random_bytes(32));
            $token = hash_hmac('sha256', 'reset:'.$id.':'.$nonce, config('app.key'));
            $expiresAt = $pending ? $previous->expires_at : $now + config('plane.reset_timeout');
            $table->upsert([[
                'user_id' => $id, 'token_hash' => hash('sha256', $token), 'account_tag' => $tag,
                'issued_at' => $pending ? $previous->issued_at : $now, 'expires_at' => $expiresAt,
                'pending_nonce' => null,
            ]], ['user_id']);

            AuthMailQueue::enqueue([
                'kind' => 'reset', 'to' => $email, 'site' => $site,
                'uidb64' => rtrim(strtr(base64_encode($id), '+/', '-_'), '='), 'token' => $token,
            ], Carbon::createFromTimestamp($expiresAt));
            return response()->json([], 202);
        });
    }

    public function consumeFor(string $id, mixed $token, #[\SensitiveParameter] string $password): Response
    {
        return DB::transaction(function () use ($id, $token, $password): Response {
            // Issuance and all consumers lock the same user before reading or replacing the token.
            $user = PlaneUser::whereKey($id)->lockForUpdate()->first();
            if (!$this->validToken($user, $token)) {
                return response('', 401);
            }
            // Public form handlers enforce the zxcvbn policy before consuming a token.
            $user->forceFill([
                'password' => DjangoPassword::encode($password),
                'is_password_autoset' => false,
                'is_email_verified' => true,
            ])->save();
            DB::table('laravel_password_reset_tokens')->where('user_id', $id)->delete();

            return response()->noContent();
        });
    }

    public function validToken(?PlaneUser $user, mixed $token): bool
    {
        if (!$this->eligible($user) || !is_string($token) || strlen($token) !== 64 || !ctype_xdigit($token)) {
            return false;
        }
        $record = DB::table('laravel_password_reset_tokens')->where('user_id', $user->getKey())
            ->where('expires_at', '>', now()->timestamp)->first();

        return $record !== null && hash_equals($record->account_tag, $this->accountTag($user))
            && hash_equals($record->token_hash, hash('sha256', $token));
    }

    private function eligible(?PlaneUser $user): bool
    {
        return $user !== null && !$user->is_bot && ($user->is_active || $user->last_logout_time === null);
    }

    private function accountTag(PlaneUser $user): string
    {
        return hash_hmac('sha256', json_encode([$user->email, $user->getAuthPassword()], JSON_THROW_ON_ERROR), config('app.key'));
    }
}
