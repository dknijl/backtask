<?php

namespace App\Console\Commands;

use App\Database\DatabaseCheckpoint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class DatabasePreflight extends Command
{
    protected $signature = 'plane:database-preflight';
    protected $description = 'Check the SQLite or PostgreSQL schema and migration history against the supported Backtask checkpoint (read only)';

    public function handle(DatabaseCheckpoint $checkpoint): int
    {
        try {
            $state = $checkpoint->inspect(DB::connection());
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());
            return self::FAILURE;
        }
        $this->info("Database checkpoint: $state");
        return self::SUCCESS;
    }
}
