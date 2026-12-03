<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laravel_admin_sessions', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->uuid('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->text('payload');
            $table->integer('last_activity')->index();
        });
        Schema::create('laravel_admin_cache', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->text('value');
            $table->bigInteger('expiration')->index();
        });
        Schema::create('laravel_admin_cache_locks', function (Blueprint $table): void {
            $table->string('key')->primary();
            $table->string('owner');
            $table->bigInteger('expiration')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_admin_cache_locks');
        Schema::dropIfExists('laravel_admin_cache');
        Schema::dropIfExists('laravel_admin_sessions');
    }
};
