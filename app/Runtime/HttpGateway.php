<?php

namespace App\Runtime;

use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\HttpException;
use Amp\Http\Client\Request as UpstreamRequest;
use Amp\Http\Client\StreamedContent;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\NullCancellation;
use Amp\Socket\InternetAddress;

final readonly class HttpGateway implements RequestHandler
{
    public function __construct(
        private DelegateHttpClient $client,
        private int $httpPort,
        private string $capability,
        private ?RequestHandler $documentSocket = null,
    ) {}

    public function handleRequest(Request $request): Response
    {
        if ($request->hasHeader('upgrade')) {
            return $this->documentSocket?->handleRequest($request) ?? new Response(404);
        }

        $peer = $request->getClient()->getRemoteAddress();
        if (!$peer instanceof InternetAddress) {
            return new Response(400);
        }

        $uri = $request->getUri()->withScheme('http')->withHost('127.0.0.1')->withPort($this->httpPort)->withUserInfo('');
        $upstream = new UpstreamRequest($uri, $request->getMethod());
        $upstream->setProtocolVersions(['1.1']);
        $upstream->setTransferTimeout(0);
        $upstream->setInactivityTimeout(120);
        $upstream->setBodySizeLimit(PHP_INT_MAX);
        $headers = self::forwardHeaders($request->getHeaders());
        foreach (array_keys($headers) as $header) {
            $name = str_replace('_', '-', $header);
            if ($name === 'forwarded' || str_starts_with($name, 'x-forwarded-') || str_starts_with($name, 'x-plane-')) {
                unset($headers[$header]);
            }
        }
        $upstream->setHeaders($headers);
        $upstream->setHeader('host', $request->getUri()->getAuthority());
        $upstream->setHeader('x-plane-listener', $this->capability);
        $upstream->setHeader('x-plane-peer', $peer->getAddress());
        $length = $request->getHeader('content-length');
        $chunked = strtolower($request->getHeader('transfer-encoding') ?? '') === 'chunked';
        if ($chunked || (int) $length > 0) {
            $upstream->setBody(StreamedContent::fromStream($request->getBody(), $chunked ? null : (int) $length));
        }

        try {
            $response = $this->client->request($upstream, new NullCancellation());
        } catch (HttpException) {
            return new Response(502, ['Cache-Control' => 'no-store']);
        }

        return new Response($response->getStatus(), self::forwardHeaders($response->getHeaders()), $response->getBody());
    }

    /** Remove hop-by-hop fields and the extension fields nominated by Connection. */
    private static function forwardHeaders(array $headers): array
    {
        $connection = strtolower(implode(',', $headers['connection'] ?? []));
        $hop = [
            'connection', 'proxy-connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization',
            'te', 'trailer', 'transfer-encoding', 'upgrade', 'expect', ...array_map('trim', explode(',', $connection)),
        ];

        return array_diff_key($headers, array_flip($hop));
    }
}
