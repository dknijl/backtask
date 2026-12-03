<?php

namespace App\Collaboration;

use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\HttpServer;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Websocket\Server\Rfc6455Acceptor;
use Amp\Websocket\Server\Websocket;
use Psr\Log\LoggerInterface;

final class DocumentEndpoint implements RequestHandler
{
    private readonly Websocket $socket;

    public function __construct(HttpServer $server, LoggerInterface $logger)
    {
        $this->socket = new Websocket($server, $logger, new Rfc6455Acceptor(new DefaultErrorHandler()), new DocumentSocket($logger));
    }

    public function handleRequest(Request $request): Response
    {
        if (rtrim($request->getUri()->getPath(), '/') !== config('document.socket_path')) {
            return new Response(404);
        }
        $origin = $request->getHeader('origin');
        if ($origin !== null && $origin !== 'http://'.$request->getUri()->getAuthority()
            && !in_array($origin, config('cors.allowed_origins'), true)) {
            return new Response(403);
        }
        if (!is_executable(config('document.codec'))) {
            return new Response(503, ['Cache-Control' => 'no-store']);
        }
        return $this->socket->handleRequest($request);
    }
}
