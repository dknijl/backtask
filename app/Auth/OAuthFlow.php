<?php

namespace App\Auth;

use Illuminate\Support\Facades\DB;

final class OAuthFlow
{
    public static function start(OAuthProvider $provider, string $surface, string $path): array
    {
        $state = bin2hex(random_bytes(32));
        $binding = bin2hex(random_bytes(32));
        $now = now()->timestamp;
        DB::table('laravel_oauth_flows')->where('expires_at', '<=', $now)->delete();
        DB::table('laravel_oauth_flows')->insert([
            'state_hash' => hash('sha256', $state), 'browser_hash' => hash('sha256', $binding),
            'configuration_tag' => $provider->configurationTag(), 'surface' => $surface,
            'next_path' => $path, 'expires_at' => $now + 600,
        ]);
        return ['url' => $provider->authorizationUrl($state, self::verifier($state, $binding)), 'binding' => $binding];
    }

    public static function consume(OAuthProvider $provider, mixed $state, mixed $binding, string $surface): object
    {
        foreach ([$state, $binding] as $value) {
            if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/D', $value)) {
                throw $provider->failure();
            }
        }
        $query = DB::table('laravel_oauth_flows')->where('state_hash', hash('sha256', $state))
            ->where('browser_hash', hash('sha256', $binding))
            ->where('configuration_tag', $provider->configurationTag())->where('expires_at', '>', now()->timestamp);
        $flow = $query->first(['surface', 'next_path']);
        if (!$flow || !in_array($surface, ['app', $flow->surface], true) || $query->delete() !== 1) {
            throw $provider->failure();
        }
        return $flow;
    }

    public static function exchange(OAuthProvider $provider, mixed $code, string $state, #[\SensitiveParameter] string $binding): array
    {
        if (!is_string($code) || $code === '' || strlen($code) > 8192) {
            throw $provider->failure();
        }
        return $provider->exchange($code, self::verifier($state, $binding));
    }

    private static function verifier(string $state, #[\SensitiveParameter] string $binding): string
    {
        return hash_hmac('sha256', 'oauth-pkce:'.$state.':'.$binding, config('app.key'));
    }
}
