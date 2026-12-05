<?php

namespace App\Runtime;

use Amp\CancelledException;
use Amp\Http\Client\HttpClientBuilder;
use Amp\TimeoutCancellation;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\InternetAddress;
use App\Collaboration\DocumentEndpoint;
use Amp\Socket\SocketException;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\Console\ServeCommand as FrameworkServeCommand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use RuntimeException;
use Throwable;

use function Amp\async;
use function Amp\delay;

final class ServeCommand extends FrameworkServeCommand
{
    protected $description = 'Serve Backtask with its database queue worker and scheduler';

    public function handle(): int
    {
        if (!config('app.key')) {
            $this->components->error('Set APP_KEY with php artisan key:generate before starting Backtask.');
            return self::FAILURE;
        }
        $database = DB::connection();
        if ($database->getDriverName() === 'sqlite') {
            $file = $database->getDatabaseName();
            if ($file === ':memory:' || !is_dir(dirname($file))) {
                $this->components->error('The local server requires a persistent SQLite file.');
                return self::FAILURE;
            }
            // Alias paths to the same database share a supervisor. Distinct local installations can run together.
            $lockPath = (realpath($file) ?: $file).'.serve.lock';
        } else {
            $lockPath = storage_path('framework/plane-serve.lock');
        }
        $lock = @fopen($lockPath, 'c+e');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $this->components->error('Cannot acquire the local installation lock. Check storage permissions and other running servers.');
            return self::FAILURE;
        }

        $stop = false;
        $reload = false;
        // Laravel disables its command signal registrar in the testing environment. The launcher
        // owns real OS children in every environment and must always drain them on shutdown.
        $oldMode = pcntl_async_signals(true);
        $signals = [];
        foreach ([SIGTERM, SIGINT, SIGHUP, SIGQUIT] as $signal) {
            $signals[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, static function () use (&$stop): void { $stop = true; });
        }
        $server = null;
        $roles = [];
        try {
            if ($database->getDriverName() === 'sqlite' && $this->call('migrate', ['--force' => true, '--seed' => true]) !== self::SUCCESS) {
                return self::FAILURE;
            }
            $this->checkInstallation();
            $privatePort = $this->reservePrivatePort();
            $capability = bin2hex(random_bytes(32));
            $server = $this->openGateway($privatePort, $capability);
            $environment = getenv();
            if (!env('APP_URL') && !env('WEB_URL') && !env('APP_BASE_URL')) {
                $host = in_array($this->host(), ['0.0.0.0', '::', '[::]'], true) ? '127.0.0.1' : $this->host();
                $environment['APP_URL'] = 'http://'.$host.':'.$this->port();
            }
            if ($this->option('env') !== null) {
                $environment['APP_ENV'] = $this->option('env');
            }
            $httpEnvironment = [
                'LARAVEL_STORAGE_PATH' => storage_path(),
                'PLANE_LISTENER_CAPABILITY' => $capability,
                'PLANE_LISTENER_PORT' => (string) $this->port(),
                'PHP_CLI_SERVER_WORKERS' => (string) max(2, (int) env('PHP_CLI_SERVER_WORKERS', 2)),
            ] + $environment;
            $uploadLimit = max(1, (int) config('instance.file_size_limit'));
            $roles['http'] = new ManagedRole('http', [
                '-d', 'upload_max_filesize='.$uploadLimit,
                '-d', 'post_max_size='.$this->requestBodyLimit(),
                '-S', "127.0.0.1:{$privatePort}", __DIR__.'/http-router.php',
            ], public_path(), $httpEnvironment);
            $this->awaitHttp($roles['http'], $privatePort, $capability);
            $worker = fn () => new ManagedRole('worker', [
                base_path('artisan'), 'queue:work', 'database', '--queue=auth-mail,membership-mail,digest-mail,domain',
                '--tries=3', '--timeout=45', '--sleep=1',
            ], base_path(), $environment);
            $roles['worker'] = $worker();
            $roles['scheduler'] = new ManagedRole('scheduler', [base_path('artisan'), 'schedule:work'], base_path(), $environment);
            if ($smtp = env('PLANE_INBOUND_SMTP_PORT')) {
                $roles['issue-mail'] = new ManagedRole('issue-mail', [base_path('artisan'), 'plane:inbound-mail', '--port='.$smtp], base_path(), $environment);
            }
            usleep(150_000);
            foreach ($roles as $role) {
                if (!$role->isRunning()) {
                    throw new RuntimeException("The {$role->name} service exited during startup.");
                }
            }
            $this->components->info("Backtask running on [http://{$this->host()}:{$this->port()}] (HTTP, worker, scheduler).");

            $file = $this->laravel->environmentFilePath();
            $digest = $this->environmentDigest($file);
            $nextCheck = microtime(true) + 1;
            $restarts = [];
            while (!$stop) {
                delay(0.1);
                foreach ($roles as $name => $role) {
                    if ($role->isRunning()) {
                        continue;
                    }
                    $now = microtime(true);
                    $restarts = array_filter($restarts, fn ($at) => $at > $now - 60);
                    if ($name !== 'worker' || count($restarts) >= 3) {
                        throw new RuntimeException("The {$name} service exited. Stopping the local application.");
                    }
                    $restarts[] = $now;
                    $this->components->warn('Queue worker exited. Restarting.');
                    ManagedRole::stopAll([$role]);
                    unset($roles['worker']);
                    delay(0.25 * count($restarts));
                    if (!$stop) {
                        $roles['worker'] = $worker();
                    }
                }
                if (!$this->option('no-reload') && microtime(true) >= $nextCheck) {
                    $nextCheck = microtime(true) + 1;
                    if ($this->environmentDigest($file) !== $digest) {
                        $this->components->info('Environment changed. Restarting all local services.');
                        $reload = true;
                        break;
                    }
                }
            }
        } catch (Throwable $e) {
            $this->components->error($e->getMessage());
            return self::FAILURE;
        } finally {
            try {
                if ($server) {
                    try {
                        async($server->stop(...))->await(new TimeoutCancellation(5));
                    } catch (CancelledException) {
                        $this->components->warn('HTTP drain timed out. Stopping private workers.');
                    }
                }
            } finally {
                ManagedRole::stopAll($roles);
                fclose($lock);
                foreach ($signals as $signal => $handler) {
                    pcntl_signal($signal, $handler);
                }
                pcntl_async_signals($oldMode);
            }
        }
        if ($reload && !$stop) {
            pcntl_exec(PHP_BINARY, $_SERVER['argv'], getenv());
            throw new RuntimeException('Unable to reload the root server.');
        }

        return self::SUCCESS;
    }

    private function checkInstallation(): void
    {
        foreach ([storage_path('framework/views'), storage_path('logs'), base_path('bootstrap/cache')] as $directory) {
            if (!is_dir($directory) || !is_writable($directory)) {
                throw new RuntimeException("The application needs write access to {$directory}.");
            }
        }
        $migrator = app(Migrator::class);
        $paths = [database_path('migrations'), ...$migrator->paths()];
        $required = array_keys($migrator->getMigrationFiles($paths));
        $tables = [
            config('queue.connections.database.table'), config('queue.failed.table'),
            config('cache.stores.database.table'), config('cache.stores.database.lock_table'),
        ];
        if (!$migrator->repositoryExists()
            || array_diff($required, $migrator->getRepository()->getRan())
            || array_filter($tables, fn ($table) => !Schema::hasTable($table))) {
            throw new RuntimeException('The database is not ready. Run php artisan migrate --seed before starting Backtask.');
        }
        DB::disconnect();
    }

    private function openGateway(int $privatePort, string $capability): SocketHttpServer
    {
        $client = (new HttpClientBuilder())->followRedirects(0)->retry(0)->skipDefaultUserAgent()
            ->skipDefaultAcceptHeader()->skipAutomaticCompression()->build();
        $logger = new Logger('http', [new StreamHandler(STDERR, Level::Warning)]);
        $ip = trim($this->host(), '[]');
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            $ip = gethostbyname($ip);
        }
        $port = $this->port();
        if ($port < 1 || $port > 65535 || !filter_var($ip, FILTER_VALIDATE_IP)) {
            throw new RuntimeException('Specify a valid host and TCP port.');
        }
        do {
            $server = HttpListener::server($logger, new DefaultHttpDriverFactory($logger, bodySizeLimit: $this->requestBodyLimit()));
            $server->expose(new InternetAddress($ip, $this->port()));
            try {
                $errors = new DefaultErrorHandler();
                $socket = new DocumentEndpoint($server, $logger);
                $server->start(new HttpGateway($client, $privatePort, $capability, $socket), $errors);
                return $server;
            } catch (SocketException $e) {
                if (!$this->canTryAnotherPort() || $this->port() >= 65535) {
                    throw $e;
                }
                $this->portOffset++;
            }
        } while (true);
    }

    private function requestBodyLimit(): int
    {
        // A valid maximum-size upload must also fit its multipart envelope.
        return max(ini_parse_quantity(ini_get('post_max_size')), (int) config('instance.file_size_limit') + 1024 * 1024);
    }

    private function reservePrivatePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if (!$socket) {
            throw new RuntimeException("Cannot bind private HTTP listener: {$error}");
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        return (int) substr(strrchr($address, ':'), 1);
    }

    private function awaitHttp(ManagedRole $http, int $port, string $capability): void
    {
        $challenge = bin2hex(random_bytes(16));
        $expected = hash_hmac('sha256', $challenge, $capability);
        $deadline = microtime(true) + 5;
        do {
            if (!$http->isRunning()) {
                throw new RuntimeException('Private PHP HTTP service exited at startup.');
            }
            $socket = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $error, 0.1);
            if ($socket) {
                stream_set_timeout($socket, 1);
                fwrite($socket, "GET / HTTP/1.0\r\nHost: localhost\r\nX-Plane-Probe: {$challenge}\r\n\r\n");
                $reply = stream_get_contents($socket, 1024);
                fclose($socket);
                if (str_ends_with($reply, "\r\n\r\n".$expected)) {
                    return;
                }
            }
            usleep(50_000);
        } while (microtime(true) < $deadline);
        throw new RuntimeException('The private PHP HTTP service did not become ready.');
    }

    private function environmentDigest(string $file): ?string
    {
        clearstatcache(true, $file);
        return is_file($file) ? hash_file('sha256', $file) : null;
    }
}
