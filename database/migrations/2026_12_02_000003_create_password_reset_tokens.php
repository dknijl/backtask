<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laravel_password_reset_tokens', function (Blueprint $table): void {
            $table->uuid('user_id')->primary();
            $table->char('token_hash', 64);
            $table->char('account_tag', 64);
            $table->bigInteger('issued_at');
            $table->bigInteger('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_password_reset_tokens');
    }
};
