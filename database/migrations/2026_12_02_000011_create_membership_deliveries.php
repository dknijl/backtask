<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laravel_membership_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('kind', 24);
            $table->uuid('object_id');
            $table->uuid('workspace_id');
            $table->uuid('actor_id');
            $table->string('state', 12)->default('pending');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('sent_at')->nullable();
            $table->index(['state', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laravel_membership_deliveries');
    }
};
