<?php

namespace Tests\Runtime;

use App\Webhooks\PinnedWebhook;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PinnedWebhookTest extends TestCase
{
    public function test_private_receiver_requires_an_operator_allowlist(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PinnedWebhook::resolve('http://127.0.0.1/plane-events', [], []);
    }

    public function test_subscribed_local_receiver_can_be_authorized_by_network(): void
    {
        $destination = PinnedWebhook::resolve('http://127.0.0.1/plane-events', [], ['127.0.0.1/32']);
        self::assertInstanceOf(PinnedWebhook::class, $destination);
    }
}
