<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_type_settings',function(Blueprint $table) {
            $table->foreignUuid('project_type_id')->primary()->constrained('project_issue_types');
            $table->string('name')->nullable();
            $table->string('color',7)->nullable();
            $table->integer('position')->default(0);
            $table->string('title_template')->nullable();
            $table->text('body_template')->nullable();
        });
        foreach (['categories','versions'] as $resource) {
            Schema::create('backtask_'.$resource,function(Blueprint $table) use($resource) {
                $table->uuid('id')->primary();
                $table->foreignUuid('project_id')->constrained('projects');
                $table->string('name');
                $table->integer('position')->default(0);
                if ($resource==='versions') {
                    $table->text('description')->nullable();
                    $table->date('start_date')->nullable();
                    $table->date('due_date')->nullable();
                    $table->boolean('archived')->default(false);
                }
                $table->unique(['project_id','name']);
            });
        }
        foreach (['issue'=>'issues','draft'=>'draft_issues'] as $owner=>$source) {
            $column=$owner.'_id';
            Schema::create('backtask_'.$owner.'_categories',function(Blueprint $t) use($column,$source) {
                $t->foreignUuid($column)->constrained($source)->cascadeOnDelete();
                $t->foreignUuid('category_id')->constrained('backtask_categories');
                $t->primary([$column,'category_id']);
            });
            Schema::create('backtask_'.$owner.'_versions',function(Blueprint $t) use($column,$source) {
                $t->foreignUuid($column)->constrained($source)->cascadeOnDelete();
                $t->foreignUuid('version_id')->constrained('backtask_versions');
                $t->string('usage',12);
                $t->primary([$column,'version_id','usage']);
            });
        }
    }

    public function down(): void
    {
        foreach (['draft_versions','draft_categories','issue_versions','issue_categories','versions','categories','type_settings'] as $table) {
            Schema::dropIfExists('backtask_'.$table);
        }
    }
};
