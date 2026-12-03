<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use Tests\UsesNativeApplication;

abstract class NativeDatabaseTestCase extends TestCase
{
    use UsesNativeApplication;

    private ?PDO $cluster = null;
    private string $database;
    private string $socket;
    private int $port;
    private string $user;
    private string $directory;

    protected function setUp(): void
    {
        $id = 'plane_rewrite_test_'.bin2hex(random_bytes(8));
        $this->directory = dirname(__DIR__, 3).'/storage/framework/testing/'.$id;
        mkdir($this->directory, 0700, true);
        $this->socket = getenv('PLANE_TEST_PG_SOCKET') ?: '';
        if ($this->socket === '') {
            $this->database = $this->directory.'/database.sqlite';
        } else {
            $this->port = (int) (getenv('PLANE_TEST_PG_PORT') ?: 5432);
            $this->user = getenv('PLANE_TEST_PG_USER') ?: 'plane';
            $this->database = $id;
            $this->cluster = new PDO("pgsql:host={$this->socket};port={$this->port};dbname=postgres", $this->user);
            $this->cluster->exec('CREATE DATABASE '.$this->database);
        }
        parent::setUp();
        $this->initializeDatabase();
    }

    protected function initializeDatabase(): void
    {
        $this->artisan('migrate', ['--seed' => true, '--force' => true])->assertSuccessful();
    }

    protected function refreshApplication(): void
    {
        // Each browser actor boots a new test app. Artisan stores its schedule callbacks statically.
        \Illuminate\Console\Application::forgetBootstrappers();
        parent::refreshApplication();
        config(['plane.local_path' => $this->directory, 'filesystems.disks.assets' => [
            'driver' => 'local', 'root' => $this->directory.'/assets', 'throw' => true,
        ], 'plane.bridge_token' => null, 'plane_mail.django_key' => 'test-key']);
        if ($this->cluster === null) {
            config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $this->database]);
        } else {
            config(['database.default' => 'pgsql', 'database.connections.pgsql.url' => null,
                'database.connections.pgsql.host' => $this->socket, 'database.connections.pgsql.port' => $this->port,
                'database.connections.pgsql.database' => $this->database, 'database.connections.pgsql.username' => $this->user,
                'database.connections.pgsql.password' => '']);
        }
        Http::preventStrayRequests();
    }

    protected function restoreDomain(): void
    {
        $sql = file_get_contents(base_path('tests/rewrite/fixtures/legacy-domain.sql'));
        if ($this->cluster === null) {
            $sql = str_replace('INSERT INTO public.', 'INSERT INTO ', $sql);
        }
        DB::transaction(static fn () => DB::unprepared($sql));
    }

    protected function tearDown(): void
    {
        DB::purge();
        parent::tearDown();
        if ($this->cluster !== null) {
            $this->cluster->exec('DROP DATABASE '.$this->database.' WITH (FORCE)');
        }
        (new Filesystem())->deleteDirectory($this->directory);
        gc_collect_cycles();
    }
}
