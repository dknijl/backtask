<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueBackfillTest extends NativeDatabaseTestCase
{
    public function test_operator_seeds_only_missing_versions_of_the_selected_workspace_and_preserves_issue_data(): void
    {
        $this->restoreDomain();
        $issue=DB::table('issues')->first();
        $scope=['workspace_id'=>$issue->workspace_id,'project_id'=>$issue->project_id,'issue_id'=>$issue->id];
        $actor=DB::table('users')->where('email','guest@example.test')->value('id');
        $body='<p>採用データを保存</p>';
        DB::table('issues')->where('id',$issue->id)->update(['description_html'=>$body,'description_stripped'=>'採用データを保存','updated_by_id'=>$actor]);
        $activity=(string) Str::uuid();
        DB::table('issue_activities')->insert($scope+['id'=>$activity,'verb'=>'updated','comment'=>'fixture','actor_id'=>$actor,
            'attachments'=>'{}','created_at'=>now(),'updated_at'=>now(),'epoch'=>now()->timestamp]);
        $this->artisan('plane:backfill-issue-versions',['--workspace'=>'absent'])->assertFailed();
        $this->assertDatabaseCount('issue_versions',0);
        foreach (['descriptions','all','all'] as $kind) {
            $this->artisan('plane:backfill-issue-versions',['kind'=>$kind,'--workspace'=>'rewrite-fixture','--batch'=>1])->assertSuccessful();
        }
        $this->assertDatabaseCount('issue_versions',1);
        $this->assertDatabaseCount('issue_description_versions',1);
        $this->assertDatabaseHas('issue_versions',$scope+['name'=>$issue->name,'state'=>$issue->state_id,'owned_by_id'=>$actor,
            'created_by_id'=>$issue->created_by_id,'activity_id'=>$activity]);
        $this->assertDatabaseHas('issue_description_versions',$scope+['owned_by_id'=>$actor,'description_html'=>$body]);
        $this->assertDatabaseHas('issues',['id'=>$issue->id,'updated_at'=>$issue->updated_at,'description_html'=>$body]);
    }
}
