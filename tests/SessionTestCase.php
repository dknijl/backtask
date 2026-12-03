<?php

namespace Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;

abstract class SessionTestCase extends TestCase
{
    use ReadsQueuedAuthMail;

    protected const USER = 'b71b7c40-7925-4226-aa6d-81406b1e918e';

    private string $database;

    protected function setUp(): void
    {
        $this->database = tempnam(sys_get_temp_dir(), 'plane-admin-');
        parent::setUp();
        $this->artisan('migrate', ['--force' => true, '--path' => 'database/migrations'])->assertSuccessful();
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('email');
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->boolean('is_bot')->default(false);
            $table->boolean('is_email_verified')->default(false);
            $table->boolean('is_password_autoset')->default(true);
            foreach (['last_active', 'last_login', 'last_login_time', 'last_logout_time', 'token_updated_at', 'updated_at'] as $column) {
                $table->timestamp($column)->nullable();
            }
            foreach (['last_login_ip', 'last_logout_ip', 'last_login_uagent', 'token'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('instances', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->timestamp('created_at');
            $table->softDeletes();
        });
        Schema::create('instance_admins', function (Blueprint $table) {
            $table->uuid('user_id');
            $table->uuid('instance_id');
            $table->integer('role');
            $table->softDeletes();
        });
        DB::table('users')->insert([
            'id' => self::USER, 'email' => 'admin@example.test',
            'password' => self::passwordHash('original-password'),
        ]);
        $instance = '300fe52b-963e-437e-9cc4-a777b9ee03f6';
        DB::table('instances')->insert(['id' => $instance, 'created_at' => now()]);
        DB::table('instance_admins')->insert(['user_id' => self::USER, 'instance_id' => $instance, 'role' => 20]);
    }

    protected function refreshApplication(): void
    {
        parent::refreshApplication();
        // The host's DB_URL or cached production config must never select the test database.
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => $this->database,
        ]);
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unlink($this->database);
    }

    protected function http(string $method, string $path, array $fields = [], array $cookies = [], array $server = []): TestResponse
    {
        // Each HTTP request gets a fresh application, exactly as it would under PHP-FPM.
        $this->refreshApplication();
        return $this->call($method, $path, $fields, $cookies, [], $server + ['HTTP_ACCEPT' => 'application/json']);
    }

    protected static function passwordHash(string $password): string
    {
        $derived = hash_pbkdf2('sha256', $password, 'django-fixture', 2000, 32, true);
        return 'pbkdf2_sha256$2000$django-fixture$'.base64_encode($derived);
    }
}
