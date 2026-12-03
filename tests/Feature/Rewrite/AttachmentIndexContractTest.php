<?php

namespace Tests\Feature\Rewrite;

use App\AttachmentSearch\IndexAttachment;
use App\AttachmentSearch\TrigramIndex;
use App\AttachmentSearch\VisibleFiles;
use App\Backtask\IssueSearch;
use App\Personal\WorkspaceData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AttachmentIndexContractTest extends NativeDatabaseTestCase
{
    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const OWNER = '00000000-0000-0000-0000-000000000001';
    private const GUEST = '00000000-0000-0000-0000-000000000002';
    private const WS = '00000000-0000-0000-0000-00000000000a';

    private function scope(string $actor): WorkspaceData
    {
        return new WorkspaceData((object)['id'=>self::WS, 'slug'=>'rewrite-fixture', 'role'=>$actor===self::GUEST?5:20], $actor);
    }

    private function file(int $number, string $name): string
    {
        $id = sprintf('30000000-1000-4000-8000-%012d', $number);
        DB::table('backtask_shared_files')->insert(['id'=>$id, 'project_id'=>self::PROJECT, 'parent_id'=>self::PROJECT,
            'kind'=>'file', 'name'=>$name, 'name_key'=>mb_strtolower($name), 'size'=>23, 'created_by_id'=>self::OWNER,
            'updated_at'=>now(), 'created_at'=>now()]);
        return $id;
    }

    private function results(Builder $query): array
    {
        return $query->orderBy('id')->get(['source','id','title','body','folder','project_id'])->toArray();
    }

    private function check(WorkspaceData $scope, string $term): array
    {
        $pattern = '%'.strtr(IssueSearch::normalize($term), ['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $original = VisibleFiles::entries($scope)->where(fn($q)=>$q
            ->whereRaw(IssueSearch::normalizedColumn('title')." LIKE ? ESCAPE '!'",[$pattern])
            ->orWhereRaw(IssueSearch::normalizedColumn('body')." LIKE ? ESCAPE '!'",[$pattern]));
        $expected = $this->results($original);
        $actual = $this->results(VisibleFiles::entries($scope,term:$term));
        self::assertEquals($expected, $actual, $term);
        return array_column($actual,'id');
    }

    public function test_current_text_matches_the_reference_across_dirty_indexed_deleted_and_revoked_rows(): void
    {
        $this->restoreDomain();
        $owner = $this->scope(self::OWNER);
        $guest = $this->scope(self::GUEST);
        $id = $this->file(1,'未処理の名前.txt');
        $other = $this->file(2,'見本.pdf');
        $source = DB::table('backtask_shared_files')->where('id',$id);
        $texts = DB::table(IndexAttachment::table('shared'));
        $body = 'ｶﾞｲﾄﾞ１ ①_100％! "引用" 🪐🪐🪐 lower and upper';
        self::assertSame([$id],$this->check($guest,'未処理'));
        $texts->insert(['attachment_id'=>$id,'state'=>'indexed','body'=>$body]);
        $terms = ['ガイド1','①','1_100%!', '%!', '""', '"引用"', '🪐🪐🪐', '0', 'LOWER','？？？','(OR)','_','NOT','!'];
        foreach ($terms as $term) $this->check($owner,$term);
        TrigramIndex::refresh('shared');
        foreach ($terms as $term) $this->check($guest,$term);
        self::assertSame([$id],$this->check($guest,'1_100%!'));

        // Construct the query before an import, then execute it after the import. Cached candidate IDs would miss this row.
        $pending = VisibleFiles::entries($owner,term:'新規発注');
        if (DB::getDriverName() === 'sqlite') {
            $peer = new \PDO('sqlite:'.DB::connection()->getDatabaseName());
            $peer->prepare('INSERT INTO plane_shared_file_texts (attachment_id,state,body) VALUES (?,?,?)')
                ->execute([$other,'indexed','新規発注']);
        } else {
            $texts->insert(['attachment_id'=>$other,'state'=>'indexed','body'=>'新規発注']);
        }
        self::assertSame([$other],array_column($this->results($pending),'id'));
        $source->update(['name'=>'改訂した仕様書.txt']);
        self::assertSame([],$this->check($owner,'未処理'));
        self::assertSame([$id],$this->check($owner,'改訂した仕様'));
        $texts->where('attachment_id',$id)->update(['body'=>'更新された本文']);
        self::assertSame([],$this->check($owner,'ガイド1'));
        self::assertSame([$id],$this->check($owner,'更新された'));
        TrigramIndex::refresh('shared');
        $source->update(['kind'=>'folder']);
        self::assertSame([],$this->check($guest,'更新された'));
        TrigramIndex::refresh('shared');
        $source->update(['kind'=>'file']);
        self::assertSame([$id],$this->check($guest,'更新された'));
        TrigramIndex::refresh('shared');
        $source->delete();
        self::assertSame([],$this->check($owner,'更新された'));
        $beforeRevocation = VisibleFiles::entries($guest,term:'新規発注');
        DB::table('project_members')->where('member_id',self::GUEST)->where('project_id',self::PROJECT)->update(['is_active'=>false]);
        self::assertSame([],$this->results($beforeRevocation));
        self::assertSame([],$this->check($guest,'新規発注'));
        self::assertSame([$other],$this->check($owner,'新規発注'));
    }

    public function test_broad_and_dirty_candidates_short_terms_and_capability_fallback_preserve_counts(): void
    {
        $this->restoreDomain();
        $scope = $this->scope(self::OWNER);
        DB::transaction(function () {
            for ($i=0;$i<140;$i++) $this->file($i,'社内仕様書-'.$i.'-test');
        });
        self::assertNull(TrigramIndex::expression('存在しない語'));
        self::assertCount(140,$this->check($scope,'仕様'));
        self::assertCount(140,$this->check($scope,'社内仕様書'));
        self::assertSame([],$this->check($scope,'存在しない語'));
        TrigramIndex::refresh('shared');
        self::assertNull(TrigramIndex::expression('社内仕様書'));
        self::assertCount(140,$this->check($scope,'社内仕様書'));
        self::assertCount(1,$this->check($scope,'書-32-test'));
        if (TrigramIndex::enabled()) self::assertNotNull(TrigramIndex::expression('書-32-test'));
        self::assertNull(TrigramIndex::expression('書'));
        $this->artisan('plane:database-preflight')->expectsOutput('Database checkpoint: native')->assertSuccessful();
    }
}
