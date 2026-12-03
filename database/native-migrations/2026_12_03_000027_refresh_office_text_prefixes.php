<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        $assetName = DB::getDriverName() === 'sqlite' ? "json_extract(attributes, '$.name')" : "attributes->>'name'";
        foreach (['issue'=>'file_assets', 'document'=>'file_assets', 'wiki'=>'backtask_wiki_attachments', 'shared'=>'backtask_shared_files'] as $source=>$table) {
            $name = $table === 'file_assets' ? $assetName : 'name';
            $office = DB::table($table)->select('id')->whereRaw("lower($name) LIKE ? OR lower($name) LIKE ?", ['%.xlsx', '%.pptx']);
            // Retain searchable bytes until a worker replaces the old extraction.
            DB::table('plane_'.$source.'_file_texts')->whereIn('attachment_id', $office)
                ->whereIn('state', ['indexed', 'empty'])->update(['state'=>'stale']);
        }
    }

    public function down(): void
    {
        foreach (['issue', 'document', 'wiki', 'shared'] as $source) {
            DB::table('plane_'.$source.'_file_texts')->where('state', 'stale')
                ->update(['state'=>DB::raw("CASE WHEN body IS NULL OR body = '' THEN 'empty' ELSE 'indexed' END")]);
        }
    }
};
