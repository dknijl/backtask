<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laravel_password_reset_tokens', function (Blueprint $table): void {
            $table->char('pending_nonce', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('laravel_password_reset_tokens', function (Blueprint $table): void {
            $table->dropColumn('pending_nonce');
        });
    }
};
