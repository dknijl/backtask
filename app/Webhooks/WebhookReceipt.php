<?php

namespace App\Webhooks;

use Closure;
use Illuminate\Support\Facades\DB;

final class WebhookReceipt
{
    /** A live HTTP attempt and operator reconciliation must never run on the same receipt together. */
    public static function exclusive(string $id, Closure $action): bool
    {
        $connection = DB::connection();
        if ($connection->getDriverName() === 'sqlite') {
            // Advisory file locks are released by the OS even if the queue process is killed mid-request.
            // Bounded stripes live alongside the shared SQLite database; colliding workers release their job.
            $bucket = substr(hash('sha256', $id), 0, 2);
            $lock = fopen($connection->getDatabaseName().'.webhook-'.$bucket.'.lock', 'c');
            if (!$lock) {
                throw new \RuntimeException('Unable to lock the webhook delivery.');
            }
            try {
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    return false;
                }
                $action();
                return true;
            } finally {
                fclose($lock);
            }
        }
        if (!$connection->selectOne('select pg_try_advisory_lock(hashtextextended(?, 42)) as claimed', [$id], false)->claimed) {
            return false;
        }
        try {
            $action();
            return true;
        } finally {
            $connection->selectOne('select pg_advisory_unlock(hashtextextended(?, 42))', [$id], false);
        }
    }
}
