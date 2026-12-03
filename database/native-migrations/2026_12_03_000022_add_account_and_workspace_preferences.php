<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        foreach (['workspace_member_invites', 'project_member_invites'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->timestampTz('expires_at')->nullable());
        }
        Schema::create('plane_digest_preferences', function (Blueprint $table): void {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('minutes');
        });
        Schema::create('backtask_project_text_rules', function (Blueprint $table): void {
            $table->foreignUuid('project_id')->primary()->constrained('projects')->cascadeOnDelete();
            $table->string('text_format',12);
        });
        Schema::create('backtask_workspace_preferences', function (Blueprint $table): void {
            $table->foreignUuid('workspace_id')->primary()->constrained('workspaces')->cascadeOnDelete();
            $table->string('text_format',12)->default('markdown');
            $table->string('default_language',12)->default('ja');
            $table->unsignedSmallInteger('project_creation_role')->default(15);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backtask_project_text_rules');
        Schema::dropIfExists('backtask_workspace_preferences');
        Schema::dropIfExists('plane_digest_preferences');
        foreach (['workspace_member_invites','project_member_invites'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('expires_at'));
        }
    }
};
