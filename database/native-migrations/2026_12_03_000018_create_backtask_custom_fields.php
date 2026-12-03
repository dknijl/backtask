<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_custom_fields',function(Blueprint $t){
            $t->uuid('id')->primary();
            $t->foreignUuid('project_id')->constrained('projects');
            $t->string('name');
            $t->string('kind',12);
            $t->boolean('required')->default(false);
            $t->integer('position')->default(0);
            $t->text('description')->nullable();
            $t->json('type_ids');
            $t->json('options');
            $t->unique(['project_id','name']);
        });
        foreach (['issue'=>'issues','draft'=>'draft_issues'] as $owner=>$table) {
            Schema::create('backtask_custom_'.$owner.'_values',function(Blueprint $t) use($owner,$table) {
                $t->foreignUuid($owner.'_id')->constrained($table)->cascadeOnDelete();
                $t->foreignUuid('field_id')->constrained('backtask_custom_fields');
                $t->json('value');
                $t->primary([$owner.'_id','field_id']);
            });
        }
    }

    public function down(): void
    {
        foreach (['backtask_custom_draft_values','backtask_custom_issue_values','backtask_custom_fields'] as $table) Schema::dropIfExists($table);
    }
};
