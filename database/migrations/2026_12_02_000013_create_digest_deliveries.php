<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laravel_digest_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('receiver_id');
            $table->uuid('issue_id');
            $table->string('state', 12)->default('queued');
            $table->timestampTz('finished_at')->nullable()->index();
        });
        Schema::create('laravel_digest_items', function (Blueprint $table): void {
            $table->uuid('log_id')->primary();
            $table->foreignUuid('digest_id')->constrained('laravel_digest_deliveries')->cascadeOnDelete();
            $table->boolean('included')->default(false);
            $table->index('digest_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_digest_items');
        Schema::dropIfExists('laravel_digest_deliveries');
    }
};
