<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_mailboxes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('project_id')->constrained('projects')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('address')->unique();
            $table->json('senders');
            $table->boolean('enabled');
            $table->timestampTz('deleted_at')->nullable();
        });
        Schema::create('backtask_inbound_mail_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('mailbox_id')->constrained('backtask_mailboxes')->cascadeOnDelete();
            $table->uuid('actor_id');
            $table->char('accepted_key', 64)->nullable();
            $table->string('outcome', 64);
            $table->foreignUuid('issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->timestampTz('created_at', 6);
            $table->unique(['mailbox_id','accepted_key']);
            $table->index(['mailbox_id','created_at']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('backtask_inbound_mail_logs');
        Schema::dropIfExists('backtask_mailboxes');
    }
};
