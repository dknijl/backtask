<?php

use App\AttachmentSearch\IndexAttachment;
use App\AttachmentSearch\TrigramIndex;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') return;
        DB::transaction(function () {
            DB::statement('CREATE TABLE plane_attachment_search_capabilities (trigram INTEGER NOT NULL CHECK (trigram IN (0,1)))');
            // SQLite 3.43 introduced delete support for contentless FTS. Older or lean builds retain exact LIKE.
            try {
                DB::statement("CREATE VIRTUAL TABLE plane_attachment_search_terms USING fts5(title,body, content='', contentless_delete=1, detail=none, tokenize='trigram case_sensitive 1')");
            } catch (QueryException $error) {
                if (!preg_match('/no such module: fts5|unrecognized option: "contentless_delete"|no such tokenizer: trigram/i', $error->getMessage())) throw $error;
                DB::table('plane_attachment_search_capabilities')->insert(['trigram'=>0]);
                return;
            }
            DB::table('plane_attachment_search_capabilities')->insert(['trigram'=>1]);
            DB::statement('CREATE TABLE plane_attachment_search_keys (id INTEGER PRIMARY KEY, source TEXT NOT NULL, attachment_id TEXT NOT NULL, dirty INTEGER NOT NULL DEFAULT 1, UNIQUE(source,attachment_id))');
            DB::statement('CREATE INDEX plane_attachment_search_dirty ON plane_attachment_search_keys(source,id) WHERE dirty=1');
            foreach (IndexAttachment::SOURCES as $source=>$table) {
                $changed = $table==='file_assets' ? 'id,attributes,entity_type' : ($source==='shared' ? 'id,name,kind' : 'id,name');
                $live = TrigramIndex::typeFilter($source, 'a');
                DB::statement("INSERT INTO plane_attachment_search_keys(source,attachment_id) SELECT ?,a.id FROM $table a WHERE $live", [$source]);
                foreach (['insert'=>"AFTER INSERT",'update'=>"AFTER UPDATE OF $changed",'delete'=>"AFTER DELETE"] as $action=>$event) {
                    $row = $action==='delete'?'OLD':'NEW';
                    $guard = TrigramIndex::typeFilter($source, $row);
                    if ($action==='update') $guard .= ' OR '.TrigramIndex::typeFilter($source, 'OLD');
                    $this->trigger("src_{$source}_$action",$table,$event,$guard,$source,"$row.id");
                }
                $this->trigger("src_{$source}_old_id",$table,'AFTER UPDATE OF id',
                    'OLD.id IS NOT NEW.id AND '.TrigramIndex::typeFilter($source,'OLD'),$source,'OLD.id');
                $texts = IndexAttachment::table($source);
                foreach (['insert'=>'AFTER INSERT','update'=>'AFTER UPDATE OF body,attachment_id','delete'=>'AFTER DELETE'] as $action=>$event) {
                    $row = $action==='delete'?'OLD':'NEW';
                    $this->trigger("txt_{$source}_$action",$texts,$event,'1=1',$source,"$row.attachment_id");
                }
                $this->trigger("txt_{$source}_old_id",$texts,'AFTER UPDATE OF attachment_id',
                    'OLD.attachment_id IS NOT NEW.attachment_id',$source,'OLD.attachment_id');
                while (TrigramIndex::refresh($source,limit:500)) {}
            }
        });
    }

    private function trigger(string $name, string $table, string $event, string $guard, string $source, string $id): void
    {
        DB::unprepared("CREATE TRIGGER plane_search_$name $event ON $table WHEN $guard BEGIN
            INSERT INTO plane_attachment_search_keys(source,attachment_id) VALUES ('$source',$id)
            ON CONFLICT(source,attachment_id) DO UPDATE SET dirty=1; END");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') return;
        DB::transaction(function () {
            foreach (array_keys(IndexAttachment::SOURCES) as $source) {
                foreach (['src','txt'] as $kind) {
                    foreach (['insert','update','delete','old_id'] as $action) DB::statement("DROP TRIGGER IF EXISTS plane_search_{$kind}_{$source}_$action");
                }
            }
            DB::statement('DROP TABLE IF EXISTS plane_attachment_search_terms');
            DB::statement('DROP TABLE IF EXISTS plane_attachment_search_keys');
            DB::statement('DROP TABLE plane_attachment_search_capabilities');
        });
    }
};
