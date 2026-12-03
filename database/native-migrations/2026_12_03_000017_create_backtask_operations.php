<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_workspace_policies', function(Blueprint $t): void {
            $t->foreignUuid('workspace_id')->primary()->constrained('workspaces')->cascadeOnDelete();
            $t->boolean('digest_enabled')->default(true);
            $t->json('workdays');
            $t->json('holidays');
        });
        Schema::create('backtask_notices', function(Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->string('title',180);
            $t->text('body');
            $t->boolean('published');
            $t->timestampTz('starts_at')->nullable();
            $t->timestampTz('ends_at')->nullable();
            $t->timestampsTz();
            $t->index(['workspace_id','published']);
        });
        Schema::create('backtask_audit_events', function(Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->uuid('actor_id');
            $t->uuid('project_id')->nullable();
            $t->string('action');
            $t->uuid('target_id')->nullable();
            $t->unsignedSmallInteger('status');
            $t->timestampTz('created_at',6);
            $t->index(['workspace_id','created_at']);
        });
        Schema::create('backtask_calendar_subscriptions', function(Blueprint $t): void {
            $t->uuid('id')->primary();
            $t->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $t->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $t->timestampTz('created_at');
            $t->unique(['workspace_id','user_id']);
        });
    }
    public function down(): void
    {
        foreach (['backtask_calendar_subscriptions','backtask_audit_events','backtask_notices','backtask_workspace_policies'] as $name) Schema::dropIfExists($name);
    }
};
