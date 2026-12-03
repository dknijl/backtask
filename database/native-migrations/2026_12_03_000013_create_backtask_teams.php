<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_teams', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->string('name');
            $table->string('name_key');
            $table->text('description');
            $table->timestamps();
            $table->unique(['workspace_id','name_key']);
        });
        foreach (['member'=>'users','project'=>'projects'] as $field=>$target) {
            Schema::create('backtask_team_'.$field.'s', function (Blueprint $table) use ($field,$target): void {
                $table->foreignUuid('team_id')->constrained('backtask_teams')->cascadeOnDelete();
                $table->foreignUuid($field.'_id')->constrained($target)->cascadeOnDelete();
                $table->primary(['team_id',$field.'_id']);
            });
        }
        Schema::create('backtask_team_grants', function (Blueprint $table): void {
            $table->foreignUuid('membership_id')->primary()->constrained('project_members')->cascadeOnDelete();
            $table->unsignedSmallInteger('role');
        });
    }

    public function down(): void
    {
        foreach (['backtask_team_grants','backtask_team_projects','backtask_team_members','backtask_teams'] as $table) Schema::dropIfExists($table);
    }
};
