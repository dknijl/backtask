<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laravel_oauth_flows', function (Blueprint $table): void {
            $table->char('state_hash', 64)->primary();
            $table->char('browser_hash', 64);
            $table->char('configuration_tag', 64);
            $table->string('surface', 5);
            $table->text('next_path');
            $table->bigInteger('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_oauth_flows');
    }
};
