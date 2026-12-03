<?php

namespace App\Collaboration;

use Closure;
use Illuminate\Support\Facades\DB;
use PDO;
use PDO\Pgsql;
use Revolt\EventLoop;
use Throwable;

/** Notify other socket listeners only after the transaction containing the edit commits. */
final class DocumentNotifications
{
    private const CONNECTION = 'plane_document_listener';
    public readonly string $source;
    private ?string $watcher = null;

    public function __construct()
    {
        $this->source = bin2hex(random_bytes(16));
    }

    public function listen(Closure $changed, Closure $disconnected, Closure $localChanges): void
    {
        if ($this->watcher !== null) {
            return;
        }
        if (DB::connection()->getDriverName() === 'sqlite') {
            // data_version on this connection changes only after a different connection commits.
            $seen = DB::scalar('PRAGMA data_version');
            $this->watcher = EventLoop::repeat(0.5, function () use (&$seen, $localChanges, $disconnected): void {
                try {
                    $next = DB::scalar('PRAGMA data_version');
                    if ($next !== $seen) {
                        $seen = $next;
                        $localChanges();
                    }
                } catch (Throwable) {
                    $this->stop();
                    $disconnected();
                }
            });
            return;
        }
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        $config = DB::connection()->getConfig();
        $connection = DB::build([...$config, 'name' => self::CONNECTION]);
        $pdo = $connection->getPdo();
        if (!$pdo instanceof Pgsql) {
            throw new \RuntimeException('Collaboration needs the PHP PostgreSQL driver.');
        }
        $pdo->exec('LISTEN plane_document_changed');
        $busy = false;
        $this->watcher = EventLoop::repeat(0.15, function () use ($pdo, $changed, $disconnected, &$busy): void {
            if ($busy) {
                return;
            }
            $busy = true;
            try {
                for ($i = 0; $i < 32 && ($notice = $pdo->getNotify(PDO::FETCH_ASSOC, 0)); $i++) {
                    $data = json_decode($notice['payload'], true, 8, JSON_THROW_ON_ERROR);
                    if (($data['source'] ?? null) !== $this->source && is_string($data['page'] ?? null)
                        && is_string($data['vector'] ?? null) && ($vector = base64_decode($data['vector'], true)) !== false) {
                        $changed($data['page'], $vector);
                    }
                }
            } catch (Throwable) {
                $this->stop();
                $disconnected();
            } finally {
                $busy = false;
            }
        });
    }

    public function publish(string $page, string $vector): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            // The local SQLite profile has one socket listener. Its peers receive the committed edit directly.
            return;
        }
        // PostgreSQL payloads are limited to 8000 bytes. For a long history the receiver
        // may simply request a full snapshot using the encoded empty Yjs state vector.
        $payload = json_encode(['source' => $this->source, 'page' => $page,
            'vector' => strlen($vector) <= 7000 ? $vector : 'AA=='], JSON_THROW_ON_ERROR);
        DB::select("select pg_notify('plane_document_changed', ?)", [$payload]);
    }

    public function stop(): void
    {
        if ($this->watcher !== null) {
            EventLoop::cancel($this->watcher);
            $this->watcher = null;
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::purge(self::CONNECTION);
            }
        }
    }
}
