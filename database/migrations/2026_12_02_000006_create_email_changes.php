<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('laravel_email_changes', function (Blueprint $table) {
            $table->uuid('user_id');
            $table->char('target', 64);
            $table->char('challenge', 64);
            $table->char('account_tag', 64);
            $table->unsignedTinyInteger('attempts');
            $table->bigInteger('expires_at')->index();
            $table->primary(['user_id', 'target']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_email_changes');
    }
};
