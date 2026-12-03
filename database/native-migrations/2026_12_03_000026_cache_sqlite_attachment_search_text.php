<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const SOURCES = ['issue', 'document', 'shared', 'wiki'];

    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') return;
        DB::transaction(function () {
            foreach (self::SOURCES as $source) {
                $table = 'plane_'.$source.'_file_texts';
                Schema::table($table, fn (Blueprint $t) => $t->text('folded_body')->nullable());
                // NULL uses the live fallback. An empty string means the original already has search form.
                DB::statement("UPDATE $table SET folded_body = CAST(plane_pack_file_text(body) AS BLOB) WHERE body IS NOT NULL");
                // Imports or repairs can replace the raw body without supplying its derived text.
                DB::unprepared("CREATE TRIGGER invalidate_{$table}_folded_body AFTER UPDATE OF body ON $table
                    WHEN NEW.body IS NOT OLD.body AND NEW.folded_body IS OLD.folded_body AND NEW.folded_body IS NOT NULL
                    BEGIN UPDATE $table SET folded_body = NULL WHERE attachment_id = NEW.attachment_id; END");
            }
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') return;
        DB::transaction(function () {
            foreach (self::SOURCES as $source) {
                $table = 'plane_'.$source.'_file_texts';
                DB::statement("DROP TRIGGER invalidate_{$table}_folded_body");
                DB::statement("ALTER TABLE $table DROP COLUMN folded_body");
            }
        });
    }
};
