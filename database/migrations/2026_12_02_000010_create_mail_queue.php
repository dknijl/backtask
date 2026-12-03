<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laravel_mail_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('laravel_mail_failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
        Schema::create('laravel_mail_deliveries', function (Blueprint $table) {
            $table->char('id', 64)->primary();
            $table->timestampTz('expires_at')->index();
            $table->string('state', 12);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_mail_deliveries');
        Schema::dropIfExists('laravel_mail_failed_jobs');
        Schema::dropIfExists('laravel_mail_jobs');
    }
};
