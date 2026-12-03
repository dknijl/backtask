<?php

namespace App\Database;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

final class LocalInstallation
{
    public static function loadKey(): void
    {
        if (!config('app.key') && is_file($key = config('plane.local_path').'/app.key')) {
            $value = trim(file_get_contents($key));
            if (!str_starts_with($value, 'base64:') || strlen(base64_decode(substr($value, 7), true) ?: '') !== 32) {
                throw new RuntimeException('Restore the local application key from backup.');
            }
            config(['app.key' => $value]);
        }
    }

    /** Only the local CLI may initialize persistent state. HTTP requests never create a new key. */
    public static function prepare(Connection $db, bool $serving): void
    {
        $file = $db->getConfig('database');
        if ($file === ':memory:') {
            return;
        }
        $directory = config('plane.local_path');
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Cannot create the local Plane storage directory.');
        }
        $lock = fopen($directory.'/initialize.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the local Plane installation.');
        }
        try {
            self::loadKey();
            if (!config('app.key')) {
                if (is_file($file) && filesize($file) > 0) {
                    throw new RuntimeException('Restore storage/framework/plane/app.key or set the original APP_KEY before using this database.');
                }
                $key = 'base64:'.base64_encode(random_bytes(32));
                $temporary = tempnam($directory, '.key-');
                if ($temporary === false || file_put_contents($temporary, $key."\n") === false || !rename($temporary, $directory.'/app.key')) {
                    throw new RuntimeException('Could not save the local application key.');
                }
                config(['app.key' => $key]);
            }
            if (!is_file($file)) {
                $handle = fopen($file, 'x');
                if (!$handle) {
                    throw new RuntimeException('Could not create the local SQLite file.');
                }
                chmod($file, 0600);
                fclose($handle);
            }
            $checkpoint = new DatabaseCheckpoint();
            $checkpoint->inspect($db);
            if ($serving) {
                // A nested migrate event must not reacquire the installation file lock.
                config(['plane.initializing' => true]);
                try {
                    if (Artisan::call('migrate', ['--database' => $db->getName(), '--force' => true, '--seed' => true]) !== 0) {
                        throw new RuntimeException('Local database migration failed. '.Artisan::output());
                    }
                } finally {
                    config(['plane.initializing' => false]);
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
