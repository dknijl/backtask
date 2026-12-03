<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('plane_document_file_texts', function (Blueprint $table) {
            $table->foreignUuid('attachment_id')->primary()->constrained('file_assets')->cascadeOnDelete();
            $table->string('state', 16);
            $table->text('body')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plane_document_file_texts');
    }
};
