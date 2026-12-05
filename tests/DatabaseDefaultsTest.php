<?php

namespace Tests;

use Illuminate\Filesystem\Filesystem;
use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class DatabaseDefaultsTest extends TestCase
{
    public function test_standard_artisan_setup_uses_dotenv_and_the_default_sqlite_database(): void
    {
        $root = dirname(__DIR__);
        $install = sys_get_temp_dir().'/plane-setup-'.bin2hex(random_bytes(8));
        $files = new Filesystem();
        try {
            foreach (['bootstrap/cache', 'database', 'storage/framework/plane', 'storage/logs'] as $directory) {
                $files->ensureDirectoryExists($install.'/'.$directory);
            }
            foreach (['artisan', 'composer.json', 'bootstrap/app.php', 'bootstrap/providers.php'] as $file) {
                copy($root.'/'.$file, $install.'/'.$file);
            }
            foreach (['vendor', 'app', 'config', 'routes', 'resources', 'database/baseline',
                'database/migrations', 'database/native-migrations', 'database/seeders'] as $directory) {
                symlink($root.'/'.$directory, $install.'/'.$directory);
            }
            copy($root.'/.env.example', $install.'/.env');
            file_put_contents($install.'/storage/framework/plane/app.key', 'unused legacy key');
            foreach (['key:generate', 'migrate', 'migrate'] as $command) {
                $process = new Process([PHP_BINARY, 'artisan', $command], $install, [
                    'APP_ENV' => false, 'APP_KEY' => false, 'DB_DATABASE' => false,
                    'DB_URL' => false, 'DB_CONNECTION' => false, 'LARAVEL_STORAGE_PATH' => false,
                    'PLANE_STORAGE_PATH' => false, 'APP_CONFIG_CACHE' => $install.'/bootstrap/cache/config.php',
                ]);
                $process->setInput("\n")->mustRun();
            }
            self::assertMatchesRegularExpression('/^APP_KEY=base64:[A-Za-z0-9+\/=]+$/m', file_get_contents($install.'/.env'));
            self::assertFileExists($install.'/database/database.sqlite');
            $db = new PDO('sqlite:'.$install.'/database/database.sqlite');
            self::assertGreaterThan(0, $db->query('SELECT COUNT(*) FROM migrations')->fetchColumn());
        } finally {
            $files->deleteDirectory($install);
        }
    }
}
