<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class LegacyRepairTest extends NativeDatabaseTestCase
{
    public function test_operator_previews_duplicate_repair_and_future_allocations_do_not_reuse_unreserved_numbers(): void
    {
        $this->restoreDomain();
        $issue=DB::table('issues')->first();
        $duplicate=(string) Str::uuid();
        $unreserved=(string) Str::uuid();
        foreach ([[$duplicate,1],[$unreserved,10]] as [$id,$sequence]) {
            DB::table('issues')->insert(array_replace((array)$issue,['id'=>$id,'sequence_id'=>$sequence,'created_at'=>now()->addDay(),'updated_at'=>now()]));
        }
        $args=['workspace'=>'rewrite-fixture','identifier'=>'REF-1'];
        $this->artisan('plane:repair-issue-sequences',$args+['--dry-run'=>true])->assertSuccessful();
        $this->assertDatabaseHas('issues',['id'=>$duplicate,'sequence_id'=>1]);
        $this->artisan('plane:repair-issue-sequences',$args)->assertSuccessful();
        $this->assertDatabaseHas('issues',['id'=>$issue->id,'sequence_id'=>1]);
        $this->assertDatabaseHas('issues',['id'=>$duplicate,'sequence_id'=>11]);
        $this->assertDatabaseHas('issue_sequences',['issue_id'=>$duplicate,'project_id'=>$issue->project_id,'sequence'=>11]);
        $this->artisan('plane:repair-issue-sequences',$args)->assertSuccessful();
        $this->postJson('/api/v1/workspaces/rewrite-fixture/projects/'.$issue->project_id.'/issues/', ['name'=>'Next'],['X-Api-Key'=>'fixture-key-owner'])
            ->assertCreated()->assertJsonPath('sequence_id',12);
        $this->artisan('plane:repair-issue-sequences',['workspace'=>'absent','identifier'=>'REF-1'])->assertFailed();
    }

    public function test_copying_legacy_comment_bodies_preserves_rich_content_and_does_not_duplicate_existing_descriptions(): void
    {
        $this->restoreDomain();
        $issue=DB::table('issues')->first();
        $stamp=['workspace_id'=>$issue->workspace_id,'project_id'=>$issue->project_id,'created_at'=>now(),'updated_at'=>now()];
        $id=(string)Str::uuid();
        DB::table('issue_comments')->insert($stamp+['id'=>$id,'issue_id'=>$issue->id,'comment_stripped'=>'原文','comment_html'=>'<p><i>原文</i></p>',
            'comment_json'=>'{"type":"doc"}','attachments'=>'{}','access'=>'INTERNAL','actor_id'=>$issue->created_by_id]);
        $stored=DB::table('issue_comments')->where('id',$id)->first();
        foreach ([1,2] as $run) $this->artisan('plane:backfill-comment-descriptions')->assertSuccessful();
        $linked=DB::table('issue_comments')->where('id',$id)->first();
        self::assertNotNull($linked->description_id);
        self::assertSame($stored->updated_at,$linked->updated_at);
        $this->assertDatabaseHas('descriptions',['id'=>$linked->description_id,'description_html'=>$stored->comment_html,'description_json'=>$stored->comment_json]);
        $this->assertDatabaseCount('descriptions',1);
    }
}
