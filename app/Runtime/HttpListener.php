<?php

namespace App\Runtime;

use Amp\Http\Server\Driver\ConnectionLimitingClientFactory;
use Amp\Http\Server\Driver\ConnectionLimitingServerSocketFactory;
use Amp\Http\Server\Driver\HttpDriverFactory;
use Amp\Http\Server\Driver\SocketClientFactory;
use Amp\Http\Server\Middleware\ConcurrencyLimitingMiddleware;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\InternetAddress;
use Amp\Socket\ResourceServerSocket;
use Amp\Socket\ServerSocketFactory;
use Amp\Socket\SocketAddress;
use Amp\Socket\SocketException;
use Amp\Sync\LocalSemaphore;
use Psr\Log\LoggerInterface;

/** Unix TCP listener shared by Artisan's HTTP gateway and standalone collaboration server. */
final class HttpListener implements ServerSocketFactory
{
    public static function server(LoggerInterface $logger, ?HttpDriverFactory $driver = null): SocketHttpServer
    {
        // One container gateway can represent many browsers behind the same proxy or NAT.
        return new SocketHttpServer($logger,
            new ConnectionLimitingServerSocketFactory(new LocalSemaphore(1000), new self()),
            new ConnectionLimitingClientFactory(new SocketClientFactory($logger), $logger, (int) config('plane.connections_per_ip')),
            [new ConcurrencyLimitingMiddleware(1000)], httpDriverFactory: $driver);
    }

    public function listen(SocketAddress|string $address, ?BindContext $bindContext = null): ResourceServerSocket
    {
        $address = is_string($address) ? \Amp\Socket\SocketAddress\fromString($address) : $address;
        if (!$address instanceof InternetAddress) {
            throw new SocketException('The HTTP gateway requires a TCP address.');
        }
        $bindContext ??= new BindContext();
        $options = $bindContext->toStreamContextArray();
        // SO_REUSEADDR permits restart with previous connections in TIME_WAIT. SO_REUSEPORT would share a live listener.
        $options['socket']['so_reuseaddr'] = true;
        $options['socket']['so_reuseport'] = false;
        $uri = 'tcp://'.$address->toString();
        $socket = @stream_socket_server($uri, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create($options));
        if ($socket === false) {
            throw new SocketException('Could not listen on '.$uri.': '.$error, $errno);
        }
        return new ResourceServerSocket($socket, $bindContext);
    }
}
