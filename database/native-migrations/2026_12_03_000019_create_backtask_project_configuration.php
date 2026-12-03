<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_project_display',function(Blueprint $t){
            $t->foreignUuid('project_id')->primary()->constrained('projects');
            $t->string('accent',7)->nullable();
            foreach (['wiki_tree','wiki_images','parent_issues','gantt','shared_files'] as $key) $t->boolean($key)->default(true);
        });
        Schema::create('backtask_project_config_backups',function(Blueprint $t){
            $t->uuid('id')->primary();
            $t->foreignUuid('project_id')->constrained('projects');
            $t->foreignUuid('created_by')->constrained('users');
            $t->json('previous');
            $t->string('after_hash',64);
            $t->timestampTz('created_at');
            $t->timestampTz('restored_at')->nullable();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('backtask_project_config_backups');
        Schema::dropIfExists('backtask_project_display');
    }
};
