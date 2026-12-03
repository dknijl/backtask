<?php

namespace App\Database;

use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Support\Facades\DB;

final class NativeMigrateCommand extends MigrateCommand
{
    protected function prepareDatabase()
    {
        $connection = DB::connection($this->option('database'));
        if ($connection->getDriverName() === 'sqlite' && !config('plane.initializing')) {
            LocalInstallation::prepare($connection, false);
        }
        // Programmatic Artisan calls also reach this boundary before Laravel creates its migration ledger.
        (new DatabaseCheckpoint())->authorizeMigration($connection);
        parent::prepareDatabase();
    }
}
