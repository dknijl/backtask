<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_wiki_pages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces');
            $table->foreignUuid('project_id')->constrained('projects');
            $table->foreignUuid('parent_id')->nullable();
            $table->foreignUuid('created_by')->constrained('users');
            $table->foreignUuid('updated_by')->constrained('users');
            $table->string('title', 255);
            $table->longText('body');
            $table->json('tags');
            $table->integer('position')->default(0);
            $table->string('visibility', 12);
            $table->unsignedInteger('version');
            $table->timestampsTz(6);
            $table->softDeletesTz('deleted_at', 6);
            $table->index(['workspace_id','project_id','parent_id']);
        });
        Schema::table('backtask_wiki_pages', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('backtask_wiki_pages');
        });
        Schema::create('backtask_wiki_versions', function (Blueprint $table) {
            $table->foreignUuid('page_id')->constrained('backtask_wiki_pages');
            $table->unsignedInteger('version');
            $table->json('snapshot');
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampTz('created_at', 6);
            $table->primary(['page_id','version']);
        });
        Schema::create('backtask_wiki_preferences', function (Blueprint $table) {
            $table->foreignUuid('page_id')->constrained('backtask_wiki_pages');
            $table->foreignUuid('user_id')->constrained('users');
            $table->boolean('starred')->default(false);
            $table->boolean('watching')->default(false);
            $table->timestampTz('visited_at', 6)->nullable();
            $table->primary(['page_id','user_id']);
        });
        Schema::create('backtask_wiki_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('page_id')->constrained('backtask_wiki_pages');
            $table->foreignUuid('created_by')->constrained('users');
            $table->string('name');
            $table->string('mime_type');
            $table->unsignedBigInteger('size');
            $table->timestampTz('created_at', 6);
            $table->softDeletesTz('deleted_at',6);
            $table->index('page_id');
        });
        Schema::create('backtask_wiki_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('page_id')->constrained('backtask_wiki_pages');
            $table->foreignUuid('user_id')->constrained('users');
            $table->unsignedInteger('version');
            $table->string('state',16);
            $table->boolean('explicit')->default(false);
            $table->unique(['page_id','user_id','version']);
        });
        Schema::create('backtask_wiki_imports', function (Blueprint $table) {
            $table->foreignUuid('project_id')->constrained('projects');
            $table->string('source',120);
            $table->string('source_id',120);
            $table->foreignUuid('page_id')->constrained('backtask_wiki_pages');
            $table->json('mapping');
            $table->primary(['project_id','source','source_id']);
        });
    }
    public function down(): void
    {
        foreach (['imports','deliveries','attachments','preferences','versions','pages'] as $table) {
            Schema::dropIfExists('backtask_wiki_'.$table);
        }
    }
};
