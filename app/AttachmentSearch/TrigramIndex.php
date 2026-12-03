<?php

namespace App\AttachmentSearch;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The accelerator selects possible IDs. VisibleFiles always verifies live text and grants. */
final class TrigramIndex
{
    public const KEYS = 'plane_attachment_search_keys';
    public const TERMS = 'plane_attachment_search_terms';
    private const LIMIT = 128;

    public static function enabled(): bool
    {
        if (DB::getDriverName() !== 'sqlite') return false;
        $status = DB::selectOne("SELECT sqlite_version() AS version,
            EXISTS(SELECT 1 FROM pragma_module_list WHERE name='fts5') AND
            EXISTS(SELECT 1 FROM sqlite_schema WHERE name=? AND type='table') AS ready", [self::TERMS]);
        return $status->ready && version_compare($status->version,'3.43.0','>=');
    }

    public static function expression(string $term): ?string
    {
        if (mb_strlen($term) < 3 || str_contains($term, "\0") || !self::enabled()) return null;
        // detail=none stores distinct trigrams per file, without positions. Verify their actual order in SQL.
        $last = mb_strlen($term) - 3;
        $grams = [];
        $steps = min(15, $last);
        for ($i=0; $i <= $steps; $i++) {
            $offset = $steps ? intdiv($i*$last, $steps) : 0;
            $grams[] = '"'.str_replace('"', '""', mb_substr($term, $offset, 3)).'"';
        }
        $fts = self::TERMS;
        $keys = self::KEYS;
        $expression = implode(' AND ', array_unique($grams));
        $overflow = DB::selectOne("SELECT 1 FROM (SELECT rowid FROM $fts WHERE $fts MATCH ?
            UNION ALL SELECT id FROM $keys WHERE dirty=1) LIMIT 1 OFFSET ?", [$expression,self::LIMIT]);
        return $overflow ? null : $expression;
    }

    public static function candidates(string $source): Builder
    {
        return DB::table('matching_attachments')->select('attachment_id')->where('source', $source);
    }

    public static function scopedRows(Builder $sources, ?string $expression): Builder
    {
        if ($expression === null) return DB::query()->fromSub($sources, 'files');
        $fts = self::TERMS;
        $keys = self::KEYS;
        // Read candidates and live grants together. The probe chooses only the plan.
        $cte = "WITH matching_attachments AS MATERIALIZED (
            SELECT k.source,k.attachment_id FROM $fts t CROSS JOIN $keys k ON k.id=t.rowid
            WHERE $fts MATCH ? AND k.dirty=0 UNION ALL SELECT source,attachment_id FROM $keys WHERE dirty=1
        ) ";
        return DB::query()->fromRaw('('.$cte.$sources->toSql().') AS files', [$expression,...$sources->getBindings()]);
    }

    public static function refresh(string $source, ?string $id=null, int $limit=200): int
    {
        if (!self::enabled()) return 0;
        $table = IndexAttachment::SOURCES[$source];
        $texts = IndexAttachment::table($source);
        $name = $table === 'file_assets' ? "json_extract(a.attributes, '$.name')" : 'a.name';
        $fts = self::TERMS;
        return DB::transaction(function () use ($source,$id,$limit,$table,$texts,$name,$fts) {
            $keys = DB::table(self::KEYS)->where('source',$source)->where('dirty',1)
                ->when($id,fn($q)=>$q->where('attachment_id',$id))->orderBy('id')->limit($limit)->pluck('id');
            if ($keys->isEmpty()) return 0;
            // These integer IDs originate in our locked SQLite transaction.
            $list = implode(',', $keys->map(fn($key) => (int) $key)->all());
            DB::delete("DELETE FROM $fts WHERE rowid IN ($list)");
            $mapping = self::KEYS;
            $eligible = self::typeFilter($source, 'a');
            DB::insert("INSERT INTO $fts(rowid,title,body) SELECT k.id,backtask_normalize(coalesce($name,'')),
                backtask_normalize(coalesce(idx.body,''))
                FROM $mapping k JOIN $table a ON a.id=k.attachment_id LEFT JOIN $texts idx ON idx.attachment_id=a.id
                WHERE k.id IN ($list) AND $eligible");
            DB::delete("DELETE FROM $mapping WHERE id IN ($list) AND NOT EXISTS
                (SELECT 1 FROM $table a WHERE a.id=$mapping.attachment_id AND $eligible)");
            DB::update("UPDATE $mapping SET dirty=0 WHERE id IN ($list)");
            return $keys->count();
        });
    }

    public static function typeFilter(string $source, string $alias): string
    {
        return match ($source) {
            'issue' => "$alias.entity_type='ISSUE_ATTACHMENT'",
            'document' => "$alias.entity_type='PAGE_DESCRIPTION'",
            'shared' => "$alias.kind='file'",
            'wiki' => '1=1',
        };
    }
}
