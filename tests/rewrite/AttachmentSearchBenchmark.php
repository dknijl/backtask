<?php

namespace Tests\Rewrite;

use App\AttachmentSearch\IndexAttachment;
use App\AttachmentSearch\VisibleFiles;
use App\Backtask\IssueSearch;
use App\Personal\WorkspaceData;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Rewrite\NativeDatabaseTestCase;

/** Explicit benchmark on a fresh temporary database. Run vendor/bin/phpunit tests/rewrite/AttachmentSearchBenchmark.php. */
final class AttachmentSearchBenchmark extends NativeDatabaseTestCase
{
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const ISSUE = '00000000-0000-0000-0000-00000000001e';
    private const PAGE = '00000000-0000-0000-0000-000000000032';
    private const OWNER = '00000000-0000-0000-0000-000000000001';
    private const GUEST = '00000000-0000-0000-0000-000000000002';
    private const WS = '00000000-0000-0000-0000-00000000000a';
    private const FILES = 16000;

    private function body(int $file): string
    {
        $sections = ['仕様確認','リリース判定','検品記録','受け入れ基準','レビュー結果','進捗報告','障害対応','期末報告'];
        $notes = ['取引先と変更履歴を照合済み。','次の納入で数量と品番を再確認。','対象の担当者に連絡済み。',
            '前回の手順を適用。','Review the signed delivery notes.','Staging checks completed.',
            '棚卸しの集計結果を確認。','社内会議で作業日を決定。','次の版で仕様書を改訂。'];
        $lines = [];
        for ($line=0; $line<18+$file%28; $line++) {
            $ref = $file*13+$line*19;
            $lines[] = $sections[$ref%count($sections)].' '.$ref.' '.$notes[($file+$line*5)%count($notes)];
        }
        $body = implode(' ', $lines)." 通期記録 No. {$file}";
        if ($file%5333 === 0) $body .= ' 個別発注書ＴＸ３';
        return $body;
    }

    private function populate(): int
    {
        $this->restoreDomain();
        DB::table('projects')->where('id', self::PROJECT)->update(['page_view'=>true, 'guest_view_all_features'=>false]);
        $stamp = '2026-12-01 12:00:00';
        $wiki = '20000000-0000-4000-8000-000000000001';
        DB::table('backtask_wiki_pages')->insert(['id'=>$wiki, 'workspace_id'=>self::WS, 'project_id'=>self::PROJECT,
            'created_by'=>self::OWNER, 'updated_by'=>self::OWNER, 'title'=>'Internal notes', 'body'=>'', 'tags'=>'[]',
            'visibility'=>'private', 'version'=>1, 'created_at'=>$stamp, 'updated_at'=>$stamp]);
        $bytes = 0;
        DB::transaction(function () use ($stamp, $wiki, &$bytes) {
            $kinds = ['issue', 'document', 'wiki', 'shared'];
            for ($i=0; $i<self::FILES; $i++) {
                $source = $kinds[$i%4];
                $id = sprintf('30000000-0000-4000-8000-%012d', $i);
                $title = "仕様書-{$i}.txt";
                $body = $this->body($i);
                $bytes += strlen($body);
                $size = strlen($body);
                $where = ['id'=>$id, 'created_at'=>$stamp];
                if ($source === 'shared') {
                    DB::table('backtask_shared_files')->insert($where + ['project_id'=>self::PROJECT, 'parent_id'=>self::PROJECT,
                        'kind'=>'file', 'name'=>$title, 'name_key'=>$title, 'size'=>$size, 'created_by_id'=>self::OWNER, 'updated_at'=>$stamp]);
                } elseif ($source === 'wiki') {
                    DB::table('backtask_wiki_attachments')->insert($where + ['page_id'=>$wiki, 'created_by'=>self::OWNER,
                        'name'=>$title, 'mime_type'=>'text/plain', 'size'=>$size]);
                } else {
                    DB::table('file_assets')->insert($where + ['workspace_id'=>self::WS, 'project_id'=>self::PROJECT,
                        'entity_type'=>$source==='issue'?'ISSUE_ATTACHMENT':'PAGE_DESCRIPTION',
                        'issue_id'=>$source==='issue'?self::ISSUE:null, 'page_id'=>$source==='document'?self::PAGE:null,
                        'asset'=>'test/'.$id, 'attributes'=>json_encode(['name'=>$title]), 'is_uploaded'=>true,
                        'is_deleted'=>false, 'is_archived'=>false, 'size'=>$size, 'updated_at'=>$stamp]);
                }
                DB::table(IndexAttachment::table($source))->insert(['attachment_id'=>$id, 'state'=>'indexed', 'body'=>$body]);
            }
        });
        DB::statement('ANALYZE');
        return $bytes;
    }

    public function test_warm_scoped_attachment_search(): void
    {
        self::assertSame('sqlite', DB::getDriverName());
        $migration = require database_path('native-migrations/2026_12_03_000026_cache_sqlite_attachment_search_text.php');
        $trigrams = require database_path('native-migrations/2026_12_03_000028_index_sqlite_attachment_trigrams.php');
        $trigrams->down();
        $migration->down();
        $bytes = $this->populate();
        $sizeBefore = DB::selectOne('select page_size*page_count as bytes from pragma_page_size(), pragma_page_count()')->bytes;
        $started = hrtime(true);
        $migration->up();
        $trigrams->up();
        $backfillMs = round((hrtime(true)-$started)/1e6,1);
        $sizeAfter = DB::selectOne('select page_size*page_count as bytes from pragma_page_size(), pragma_page_count()')->bytes;
        $scopes = [];
        foreach (['owner'=>[self::OWNER,20], 'guest'=>[self::GUEST,5]] as $actor=>[$id,$role]) {
            $scopes[$actor] = new WorkspaceData((object)['id'=>self::WS,'slug'=>'rewrite-fixture','role'=>$role], $id);
        }
        $samples = [];
        $digests = [];
        $cases = ['broad'=>'通期記録','selective'=>'個別発注書TX3','filename'=>'仕様書-3335.txt'];
        for ($round=0; $round<=9; $round++) {
            foreach ($scopes as $role=>$scope) {
                foreach ($cases as $case=>$term) {
                    foreach (($round%2===0 ? ['baseline','candidate'] : ['candidate','baseline']) as $side) {
                        $start = hrtime(true);
                        $query = VisibleFiles::entries($scope, null, $side==='candidate'?$term:'');
                        if ($side === 'baseline') {
                            $pattern = '%'.IssueSearch::normalize($term).'%';
                            $query->where(fn($q)=>$q->whereRaw(IssueSearch::normalizedColumn('title')." LIKE ? ESCAPE '!'", [$pattern])
                                ->orWhereRaw(IssueSearch::normalizedColumn('body')." LIKE ? ESCAPE '!'", [$pattern]));
                        }
                        $count = (clone $query)->count();
                        $rows = $query->orderByDesc('activity_at')->orderBy('id')->limit(25)->get()->map(fn($row)=>[
                            $row->source,$row->id,$row->title,VisibleFiles::url($scope,$row),IssueSearch::snippet($row->body,$term),
                        ])->all();
                        $elapsed = (hrtime(true)-$start)/1e6;
                        $key = $role.'-'.$case;
                        if ($round) $samples[$key][$side][] = $elapsed;
                        $digest = hash('sha256', json_encode([$count,$rows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
                        $digests[$key] ??= [$count,$digest];
                        self::assertSame($digests[$key],[$count,$digest]);
                        if ($role === 'guest') self::assertSame(['shared'], array_values(array_unique(array_column($rows,0))));
                    }
                }
            }
        }
        foreach ($samples as $case=>&$sides) {
            foreach ($sides as &$ms) {
                $chronological = array_map(fn($value) => round($value,1), $ms);
                sort($ms);
                $ms = ['runs'=>count($ms),'p50_ms'=>round($ms[4],1),'p95_ms'=>round($ms[8],1),'samples_ms'=>$chronological];
            }
        }
        unset($ms,$sides);
        $query = VisibleFiles::entries($scopes['owner'],term:$cases['selective'])->orderByDesc('activity_at')->orderBy('id')->limit(25);
        $plan = array_column(DB::select('EXPLAIN QUERY PLAN '.$query->toSql(),$query->getBindings()),'detail');
        foreach (['owner-broad'=>16000,'guest-broad'=>4000,'owner-selective'=>4,'guest-selective'=>1,'owner-filename'=>1,'guest-filename'=>1] as $case=>$count) {
            self::assertSame($count,$digests[$case][0]);
        }
        fwrite(STDOUT, json_encode(['php'=>PHP_VERSION,'sqlite'=>DB::selectOne('select sqlite_version() as v')->v,
            'os'=>php_uname('s').' '.php_uname('r').' '.php_uname('m'),
            'files'=>self::FILES,'body_bytes'=>$bytes,'db_bytes_before'=>$sizeBefore,'db_bytes_after'=>$sizeAfter,
            'backfill_ms'=>$backfillMs,'results'=>$digests,'latency'=>$samples,'selective_plan'=>array_values(array_unique($plan))],
            JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
    }
}
