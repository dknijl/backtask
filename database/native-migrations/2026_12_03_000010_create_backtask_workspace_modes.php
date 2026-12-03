<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('backtask_workspace_modes', function (Blueprint $table): void {
            $table->foreignUuid('workspace_id')->primary()->constrained('workspaces')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backtask_workspace_modes');
    }
};
