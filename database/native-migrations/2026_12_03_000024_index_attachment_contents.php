<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const SOURCES = ['issue' => 'file_assets', 'wiki' => 'backtask_wiki_attachments', 'shared' => 'backtask_shared_files'];

    public function up(): void
    {
        foreach (self::SOURCES as $source => $parent) {
            Schema::create('plane_'.$source.'_file_texts', function (Blueprint $table) use ($parent) {
                $table->foreignUuid('attachment_id')->primary()->constrained($parent)->cascadeOnDelete();
                $table->string('state', 16);
                $table->text('body')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::SOURCES) as $source) Schema::dropIfExists('plane_'.$source.'_file_texts');
    }
};
