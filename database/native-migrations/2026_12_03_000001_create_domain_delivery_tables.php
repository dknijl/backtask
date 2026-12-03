<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('laravel_workspace_seeds', function (Blueprint $table) {
            $table->uuid('workspace_id')->primary();
            $table->timestampTz('created_at')->useCurrent();
        });
        Schema::create('laravel_project_webhook_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('webhook_id');
            $table->uuid('project_id');
            $table->text('payload');
            $table->string('state', 16);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['webhook_id', 'project_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_project_webhook_deliveries');
        Schema::dropIfExists('laravel_workspace_seeds');
    }
};
