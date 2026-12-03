<?php

namespace App\Console\Commands;

use App\Maintenance\TrashRetention;
use Illuminate\Console\Command;

final class PruneTrash extends Command
{
    protected $signature = 'plane:prune-trash {--dry-run : Count expired rows without deleting records or files}';
    protected $description = 'Purge expired Plane trash after its configured recovery period';

    public function handle(TrashRetention $trash): int
    {
        if (config('plane.runtime') !== 'native') return self::FAILURE;
        $result = $trash->sweep((bool)$this->option('dry-run'));
        $this->info("Expired roots: {$result['eligible']}. Purged roots: {$result['purged']}. Retained dependencies: {$result['deferred']}.");
        return self::SUCCESS;
    }
}
