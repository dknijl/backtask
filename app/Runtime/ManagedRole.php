<?php

namespace App\Runtime;

use RuntimeException;

final class ManagedRole
{
    private int $pid;

    /** @var resource */
    private $process;

    public function __construct(
        public readonly string $name,
        array $arguments,
        string $directory,
        array $environment,
    ) {
        $this->process = proc_open(
            [PHP_BINARY, __DIR__.'/run-role.php', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR],
            $pipes, $directory, $environment,
        );
        if (!is_resource($this->process)) {
            throw new RuntimeException("Unable to start {$name}.");
        }
        $this->pid = proc_get_status($this->process)['pid'];
    }

    public function isRunning(): bool
    {
        return proc_get_status($this->process)['running'];
    }

    /** Stop all roles together to bound shutdown time even when a descendant is waiting on I/O. */
    public static function stopAll(array $roles): void
    {
        foreach ($roles as $role) {
            // A reserved job may have a child renderer or HTTP client of its own. Let the worker
            // finish it before terminating the whole process group at the drain deadline.
            if ($role->name === 'worker' && $role->isRunning()) {
                proc_terminate($role->process, SIGTERM);
            } else {
                $role->signal(SIGTERM);
            }
        }
        $deadline = hrtime(true) + config('plane.worker_drain_seconds', 5) * 1_000_000_000;
        do {
            $running = false;
            foreach ($roles as $role) {
                $leaderRunning = $role->isRunning();
                // As container PID 1 we adopt the private HTTP server's children. An
                // unreaped child keeps its group present even after its work has ended.
                if (!$leaderRunning && getmypid() === 1) {
                    while (pcntl_waitpid(-$role->pid, $status, WNOHANG) > 0) {}
                }
                if ($leaderRunning || posix_kill(-$role->pid, 0)) {
                    $running = true;
                }
            }
            if (!$running) {
                break;
            }
            usleep(50_000);
        } while (hrtime(true) < $deadline);

        foreach ($roles as $role) {
            $role->signal(SIGKILL);
            proc_close($role->process);
        }
    }

    private function signal(int $signal): void
    {
        // A shutdown can arrive after proc_open but before the child establishes its group.
        if (!posix_kill(-$this->pid, $signal) && $this->isRunning()) {
            proc_terminate($this->process, $signal);
        }
    }
}
