<?php

namespace Tests\Runtime;

use Amp\Http\Client\DelegateHttpClient;
use Amp\Http\Client\Request as UpstreamRequest;
use Amp\Http\Client\Response as UpstreamResponse;
use Amp\Http\Server\Driver\Client;
use Amp\Http\Server\Request;
use Amp\Socket\InternetAddress;
use App\Runtime\HttpGateway;
use League\Uri\Http;
use PHPUnit\Framework\TestCase;

final class HttpGatewayTest extends TestCase
{
    public function test_forwards_body_cookies_and_redirects_with_the_original_authority(): void
    {
        $peer = $this->createStub(Client::class);
        $peer->method('getRemoteAddress')->willReturn(new InternetAddress('192.0.2.7', 51463));
        $request = new Request($peer, 'POST', Http::new('http://plane.example:9010/auth/sign-in/?next=%2F'), [
            'Host' => 'plane.example:9010', 'Connection' => 'keep-alive, Transient',
            'Transient' => 'discard', 'X-Forwarded-For' => 'untrusted', 'X_Plane_Peer' => 'untrusted',
            'Cookie' => 'csrftoken=abc', 'Content-Type' => 'text/plain', 'Content-Length' => '6',
        ], 'sample');

        $client = $this->createMock(DelegateHttpClient::class);
        $client->expects(self::once())->method('request')->willReturnCallback(function (UpstreamRequest $upstream) {
            self::assertSame('http://127.0.0.1:4011/auth/sign-in/?next=%2F', (string) $upstream->getUri());
            self::assertSame('plane.example:9010', $upstream->getHeader('host'));
            self::assertSame('192.0.2.7', $upstream->getHeader('x-plane-peer'));
            self::assertNull($upstream->getHeader('x-forwarded-for'));
            self::assertNull($upstream->getHeader('x_plane_peer'));
            self::assertNull($upstream->getHeader('transient'));
            self::assertSame('csrftoken=abc', $upstream->getHeader('cookie'));
            self::assertSame('sample', \Amp\ByteStream\buffer($upstream->getBody()->getContent()));

            return new UpstreamResponse('1.1', 302, null, [
                'Set-Cookie' => ['session=a; Path=/; HttpOnly', 'csrf=b; Path=/'],
                'Location' => 'http://plane.example:9010/home/', 'Connection' => 'close',
            ], 'redirect', $upstream);
        });
        $response = (new HttpGateway($client, 4011, 'capability'))->handleRequest($request);
        self::assertSame(302, $response->getStatus());
        self::assertCount(2, $response->getHeaderArray('set-cookie'));
        self::assertSame('http://plane.example:9010/home/', $response->getHeader('location'));
        self::assertNull($response->getHeader('connection'));
        self::assertSame('redirect', \Amp\ByteStream\buffer($response->getBody()));
    }
}
