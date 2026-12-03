<?php

namespace App\Webhooks;

use App\Runtime\PinnedHttpTarget;

final readonly class PinnedWebhook
{
    private function __construct(private string $url, private string $target) {}

    public static function resolve(string $url, array $allowedHosts, array $allowedIps): self
    {
        $target = PinnedHttpTarget::resolve($url, $allowedHosts, $allowedIps);
        return new self($target->url, $target->connectTo);
    }

    /** @return array{errno:int,status:int,response:string,headers:array} */
    public function post(string $body, array $headers): array
    {
        $request = curl_init($this->url);
        $response = '';
        $responseHeaders = [];
        $truncated = false;
        $headerBytes = 0;
        $headerLines = [];
        foreach ($headers as $name => $value) {
            $headerLines[] = "{$name}: {$value}";
        }
        curl_setopt_array($request, [
            CURLOPT_CONNECT_TO => [$this->target], CURLOPT_PROXY => '', CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 30,
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headerBytes, &$responseHeaders): int {
                $headerBytes += strlen($line);
                if ($headerBytes <= 32768 && str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $responseHeaders[$name] = trim($value);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$response, &$truncated): int {
                $room = 10240 - strlen($response);
                $response .= substr($chunk, 0, $room);
                $truncated = $truncated || strlen($chunk) > $room;
                return strlen($chunk);
            },
        ]);
        curl_exec($request);
        return [
            'errno' => curl_errno($request), 'status' => curl_getinfo($request, CURLINFO_RESPONSE_CODE),
            'response' => mb_scrub($response, 'UTF-8').($truncated ? '... [truncated]' : ''),
            'headers' => $responseHeaders,
        ];
    }
}
