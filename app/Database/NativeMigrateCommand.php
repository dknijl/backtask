<?php

namespace App\Database;

use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Support\Facades\DB;

final class NativeMigrateCommand extends MigrateCommand
{
    protected function prepareDatabase()
    {
        $connection = DB::connection($this->option('database'));
        // Let Artisan prompt for or create a missing database before inspecting its schema.
        $this->repositoryExists();
        $checkpoint = new DatabaseCheckpoint();
        $checkpoint->authorizeMigration($connection);
        if ($connection->getSchemaBuilder()->hasTable('laravel_admin_migrations')) {
            if ($this->option('pretend')) {
                throw new \RuntimeException('Run migrate to upgrade the legacy migration history before using --pretend.');
            }
            $connection->transaction(static function () use ($connection): void {
                $connection->getSchemaBuilder()->rename('laravel_admin_migrations', 'migrations');
                if ($connection->getDriverName() === 'pgsql') {
                    $connection->statement('ALTER TABLE migrations RENAME CONSTRAINT laravel_admin_migrations_pkey TO migrations_pkey');
                    $connection->statement('ALTER SEQUENCE laravel_admin_migrations_id_seq RENAME TO migrations_id_seq');
                }
            });
        }
        parent::prepareDatabase();
    }
}
