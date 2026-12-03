<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_watch_notes', function (Blueprint $table): void {
            $table->foreignUuid('subscription_id')->primary()->constrained('issue_subscribers')->cascadeOnDelete();
            $table->text('note');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backtask_watch_notes');
    }
};
