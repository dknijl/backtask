<?php

namespace App\WorkItems;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateApiKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->header('X-Api-Key');
        if (!$key) {
            ProjectAccess::reject(['detail' => 'Authentication credentials were not provided.'], 403);
        }
        $now = now();
        $token = self::token($key);
        if (!$token) {
            ProjectAccess::reject(['detail' => 'Given API token is not valid'], 403);
        }
        $request->attributes->set('key_id', $token->id);
        if (!preg_match('~^(\d+)/(sec(?:ond)?|min(?:ute)?|hour|day|s|m|h|d)$~i', config('plane.api_rate'), $rate)) {
            throw new \RuntimeException('Invalid API_KEY_RATE_LIMIT.');
        }
        $cache = 'v1:'.$token->id;
        $window = ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][strtolower($rate[2][0])];
        $hits = RateLimiter::hit($cache, $window);
        if ($hits > (int) $rate[1]) {
            return response()->json(['detail' => 'Request was throttled.'], 429, ['Retry-After' => RateLimiter::availableIn($cache)]);
        }
        DB::table('api_tokens')->where('id', $token->id)->update(['last_used' => $now]);
        $request->attributes->set('key_user', $token->user_id);
        $request->attributes->set('key_workspace', $token->workspace_id);
        $response = $next($request);
        $response->headers->set('X-RateLimit-Remaining', max(0, (int) $rate[1] - $hits));
        $response->headers->set('X-RateLimit-Reset', time() + RateLimiter::availableIn($cache));
        return $response;
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($request->attributes->has('key_id')) {
            try {
                \App\Jobs\RecordApiActivity::enqueue($request, $response);
            } catch (\Throwable $error) {
                report($error);
            }
        }
    }

    public static function token(#[\SensitiveParameter] string $key): ?object
    {
        return self::activeTokens()->where('k.token',$key)->first();
    }

    public static function activeTokens(): \Illuminate\Database\Query\Builder
    {
        return DB::table('api_tokens as k')->join('users as u', 'u.id', '=', 'k.user_id')
            ->whereNull('k.deleted_at')->where('k.is_active', true)->where('u.is_active', true)
            ->where(fn ($query) => $query->whereNull('k.expired_at')->orWhere('k.expired_at', '>', now()))
            ->select(['k.id','k.user_id','k.workspace_id','u.email']);
    }
}
