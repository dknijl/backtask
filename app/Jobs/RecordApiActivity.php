<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final readonly class RecordApiActivity implements ShouldQueue, ShouldBeEncrypted
{
    private const LIMIT = 10240;
    private const REDACTED = '[REDACTED]';

    private function __construct(private array $row) {}

    public static function enqueue(Request $request, Response $response): void
    {
        $apiKey = $request->headers->get('X-Api-Key');
        $headers = $request->headers->all();
        $secrets = array_filter([$apiKey, $request->headers->get('Authorization'), $request->headers->get('Cookie')]);
        $redact = fn ($value) => self::redact($value, $secrets);
        $type = $request->headers->get('Content-Type', '');
        $body = null;
        if ($request->isJson() && (int) $request->headers->get('Content-Length') <= 1048576) {
            $body = self::jsonBody($request->getContent(), $secrets);
        } elseif (str_starts_with($type, 'application/x-www-form-urlencoded')) {
            $body = self::encode($redact($request->request->all()));
        } elseif ((int) $request->headers->get('Content-Length') > 0) {
            $body = '[Content omitted]';
        }
        $content = $response->getContent();
        $responseBody = null;
        if (is_string($content) && $content !== '') {
            $responseBody = str_contains($response->headers->get('Content-Type', ''), 'json')
                ? self::jsonBody($content, $secrets) : '[Content omitted]';
        }
        $now = now('UTC');
        $row = ['id'=>(string) Str::uuid(), 'created_at'=>$now, 'updated_at'=>$now,
            'token_identifier'=>hash_hmac('sha256', $apiKey, config('plane_mail.django_key') ?: config('app.key')),
            'path'=>self::bounded($redact($request->getPathInfo())), 'method'=>$request->method(),
            'query_params'=>self::bounded(http_build_query($redact($request->query->all()))),
            'headers'=>self::encode($redact($headers)), 'body'=>$body, 'response_body'=>$responseBody,
            'response_code'=>$response->getStatusCode(), 'ip_address'=>$request->ip(),
            'user_agent'=>self::bounded($redact($request->userAgent() ?? ''))];
        Queue::connection('database')->pushOn('domain', new self($row));
    }

    public function handle(): void
    {
        // The queue can repeat a reserved job after the log transaction committed.
        DB::table('api_activity_logs')->insertOrIgnore($this->row);
    }

    private static function jsonBody(string $content, array $secrets): ?string
    {
        if ($content === '') return null;
        if (strlen($content) > 1048576) return '[Content omitted]';
        $json = json_decode($content, true);
        if (json_last_error() !== JSON_ERROR_NONE) return '[Could not decode content]';
        return self::encode(self::redact($json, $secrets));
    }

    private static function redact(mixed $value, array $secrets): mixed
    {
        if (is_string($value)) return str_replace($secrets, self::REDACTED, $value);
        if (!is_array($value)) return $value;
        foreach ($value as $key => $item) {
            $value[$key] = preg_match('/key|token|secret|password|cookie|authorization|signature|credential/i', (string) $key)
                ? self::REDACTED : self::redact($item, $secrets);
        }
        return $value;
    }

    private static function encode(mixed $value): string
    {
        return self::bounded(json_encode($value, JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE|JSON_THROW_ON_ERROR));
    }

    private static function bounded(string $value): string
    {
        return mb_strlen($value) > self::LIMIT ? mb_substr($value, 0, self::LIMIT).'... [truncated]' : $value;
    }
}
