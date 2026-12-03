<?php

namespace Tests;

use App\Auth\CookieSecurity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CookieSecurityTest extends TestCase
{
    public static function installations(): array
    {
        return [
            ['auto', 'http://plane.lan', 'http://plane.lan', false],
            ['auto', 'https://admin.lan', 'http://plane.lan', true],
            [null, 'http://api.lan', 'https://plane.lan, https://admin.lan', true],
            [true, 'http://api.lan', '', true],
            [false, 'https://plane.lan', '', false],
            [null, null, null, true],
        ];
    }

    #[DataProvider('installations')]
    public function test_configured_surface_and_explicit_override(mixed $override, ?string $origin, ?string $cors, bool $expected): void
    {
        $this->assertSame($expected, CookieSecurity::secure($override, $origin, $cors));
    }
}
