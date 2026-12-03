<?php

namespace App\Console\Commands;

use Amp\Http\Server\DefaultErrorHandler;
use App\Runtime\HttpListener;
use Amp\Socket\InternetAddress;
use App\Collaboration\DocumentEndpoint;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;

use function Amp\trapSignal;

final class ServeCollaboration extends Command
{
    protected $signature = 'plane:collaboration {--host=127.0.0.1} {--port=3100}';
    protected $description = 'Serve authenticated project-page WebSocket upgrades';

    public function handle(): int
    {
        if (config('plane.runtime') !== 'native' || !is_executable(config('document.codec'))) {
            $this->error('Configure the native root application and install the document codec before starting collaboration.');
            return self::FAILURE;
        }
        DB::table('pages')->limit(1)->get(['id']);
        $port = filter_var($this->option('port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (!$port) {
            $this->error('Specify a valid TCP port.');
            return self::FAILURE;
        }
        $logger = new Logger('collaboration', [new StreamHandler(STDERR, Level::Warning)]);
        $server = HttpListener::server($logger);
        $server->expose(new InternetAddress($this->option('host'), $port));
        $server->start(new DocumentEndpoint($server, $logger), new DefaultErrorHandler());
        try {
            $this->info("Collaboration listener is ready on {$this->option('host')}:{$port}.");
            trapSignal([SIGINT, SIGTERM]);
        } finally {
            $server->stop();
        }
        return self::SUCCESS;
    }
}
