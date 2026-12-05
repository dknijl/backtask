<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class SkeletonConfigurationTest extends TestCase
{
    public function test_standard_environment_settings_reach_laravel_and_plane(): void
    {
        $process = new Process([PHP_BINARY, '-r', <<<'SCRIPT'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->useEnvironmentPath(sys_get_temp_dir().'/unused-'.bin2hex(random_bytes(8)));
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            echo json_encode([config('app.name'), config('cache.default'), config('queue.default'), config('session.driver'),
                config('session.path'), config('session.lifetime'), config('plane.session_age')]);
            SCRIPT], dirname(__DIR__), [
            'APP_NAME' => false, 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'SESSION_DRIVER' => 'file',
            'SESSION_LIFETIME' => '17', 'SESSION_PATH' => '/admin', 'ADMIN_SESSION_COOKIE_AGE' => false,
            'APP_CONFIG_CACHE' => sys_get_temp_dir().'/unused-'.bin2hex(random_bytes(8)).'.php',
        ]);
        self::assertSame(['Backtask', 'array', 'sync', 'file', '/admin', 17, 1020],
            json_decode($process->mustRun()->getOutput(), true, flags: JSON_THROW_ON_ERROR));
    }
}
