<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_batches', function(Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignUuid('actor_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind',10);
            $table->timestampTz('created_at')->useCurrent();
        });
        Schema::create('backtask_batch_rows', function(Blueprint $table): void {
            $table->foreignUuid('batch_id')->constrained('backtask_batches')->cascadeOnDelete();
            $table->integer('position');
            $table->json('payload');
            $table->json('previous')->nullable();
            $table->string('fingerprint',64);
            $table->uuid('issue_id')->nullable();
            $table->string('version')->nullable();
            $table->string('status',12);
            $table->string('error')->nullable();
            $table->primary(['batch_id','position']);
            $table->index(['batch_id','fingerprint']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('backtask_batch_rows');
        Schema::dropIfExists('backtask_batches');
    }
};
