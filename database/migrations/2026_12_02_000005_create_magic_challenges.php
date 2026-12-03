<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laravel_magic_challenges', function (Blueprint $table): void {
            $table->char('mailbox_key', 64)->primary();
            $table->bigInteger('window_ends')->default(0);
            $table->unsignedSmallInteger('issued')->default(0);
            $table->bigInteger('expires_at')->default(0)->index();
            $table->char('code_hash', 64)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_magic_challenges');
    }
};
