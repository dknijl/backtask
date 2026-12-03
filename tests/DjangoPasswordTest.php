<?php

namespace Tests;

use App\Auth\DjangoPassword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjangoPasswordTest extends TestCase
{
    #[DataProvider('supportedCredentials')]
    public function test_recognizes_existing_credentials_without_rehashing(string $encoded): void
    {
        self::assertTrue(DjangoPassword::matches('パスワード example', $encoded));
        self::assertFalse(DjangoPassword::matches('incorrect', $encoded));
    }

    public static function supportedCredentials(): array
    {
        return [
            // PBKDF2 vectors generated with the project's Django password hashers.
            ['pbkdf2_sha256$3500$fixtureSalt$K0voJxTff4fCgu7wFatzNspnCXbKtew9vAYPOOfBMuM='],
            ['pbkdf2_sha1$3500$fixtureSalt$q7tfPV836UOwWJnDGYm3kMd80l0='],
            ['bcrypt_sha256$$2b$04$ji1xnksQv/l5AXV9JJIG0ezeyat76suKd6uD/SlkEJe.QXY1eXcka'],
            ['argon2$argon2id$v=19$m=1024,t=1,p=1$VzZ4WmRtWno1MFVpa1M1cg$lU9RLO1Y8VUo1psHQ31ebaWbIAt7Xd1wV612wyKjCnQ'],
        ];
    }

    public function test_unknown_unusable_and_invalid_encodings_fail_closed(): void
    {
        foreach (['!unusable', 'custom$format', 'pbkdf2_sha256$zero$salt$digest', 'pbkdf2_sha256$1'] as $encoded) {
            self::assertFalse(DjangoPassword::matches('password', $encoded));
        }
    }
}
