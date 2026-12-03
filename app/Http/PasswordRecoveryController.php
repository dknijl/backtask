<?php

namespace App\Http;

use App\Auth\DjangoPassword;
use App\Auth\PlaneUser;
use App\Mail\AuthMailQueue;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PasswordRecoveryController
{
    public function issue(Request $request): JsonResponse
    {
        $id = $request->json('user_id');
        $email = $request->json('email');
        if (!Str::isUuid($id) || !is_string($email)) {
            return response()->json([], 401);
        }

        $site = $request->validate(['mail_site' => ['sometimes', 'required', 'string', 'url:http,https', 'max:2048']])['mail_site'] ?? null;

        return $this->issueFor($id, $email, $site);
    }

    public function issueFor(string $id, string $email, ?string $site): JsonResponse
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

            // Retries of an unacknowledged Celery publish reproduce the same link. A database
            // backup alone cannot derive it: only a random nonce is retained, never the bearer token.
            $pending = $reusable && $previous->pending_nonce !== null;
            $nonce = $pending ? $previous->pending_nonce : bin2hex(random_bytes(32));
            $token = hash_hmac('sha256', 'reset:'.$id.':'.$nonce, config('app.key'));
            $expiresAt = $pending ? $previous->expires_at : $now + config('plane.reset_timeout');
            $table->upsert([[
                'user_id' => $id, 'token_hash' => hash('sha256', $token), 'account_tag' => $tag,
                'issued_at' => $pending ? $previous->issued_at : $now, 'expires_at' => $expiresAt,
                'pending_nonce' => $site === null ? $nonce : null,
            ]], ['user_id']);

            if ($site !== null) {
                AuthMailQueue::enqueue([
                    'kind' => 'reset', 'to' => $email, 'site' => $site,
                    'uidb64' => rtrim(strtr(base64_encode($id), '+/', '-_'), '='), 'token' => $token,
                ], Carbon::createFromTimestamp($expiresAt));
                return response()->json([], 202);
            }
            return response()->json(['token' => $token]);
        });
    }

    public function queued(Request $request): Response
    {
        $id = $request->json('user_id');
        $token = $request->json('token');
        if (!Str::isUuid($id) || !is_string($token) || strlen($token) !== 64) {
            return response('', 401);
        }
        // An acknowledgement for a consumed or superseded token is a no-op.
        DB::table('laravel_password_reset_tokens')->where('user_id', $id)
            ->where('token_hash', hash('sha256', $token))->whereNotNull('pending_nonce')
            ->update(['pending_nonce' => null]);
        return response()->noContent();
    }

    public function check(Request $request): Response
    {
        $id = $request->json('user_id');
        $user = Str::isUuid($id) ? PlaneUser::find($id) : null;
        return $this->validToken($user, $request->json('token')) ? response()->noContent() : response('', 401);
    }

    public function consume(Request $request): Response
    {
        $id = $request->json('user_id');
        $password = $request->json('password');
        $token = $request->json('token');
        if (!Str::isUuid($id) || !is_string($password) || $password === '') {
            return response('', 401);
        }
        return $this->consumeFor($id, $token, $password);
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
