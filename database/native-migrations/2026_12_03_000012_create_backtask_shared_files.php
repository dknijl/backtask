<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_shared_files', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->uuid('parent_id');
            $table->string('kind', 8);
            $table->string('name');
            $table->string('name_key');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->uuid('issue_id')->nullable();
            $table->uuid('page_id')->nullable();
            $table->uuid('created_by_id');
            $table->timestamps();
            $table->unique(['project_id', 'parent_id', 'name_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backtask_shared_files');
    }
};
