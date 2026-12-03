<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('native_draft_recipients', function (Blueprint $table) {
            $table->foreignUuid('draft_id')->constrained('draft_issues')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['draft_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('native_draft_recipients');
    }
};
