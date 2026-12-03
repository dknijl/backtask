<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class DemoWorkspaceTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_operator_builds_a_new_workspace_with_selected_sizes_membership_relations_and_reserves_issue_keys(): void
    {
        $this->restoreDomain();
        $args=['slug'=>'demo-team','owner'=>'owner@example.test','--name'=>'Training','--member'=>['guest@example.test'],
            '--project'=>['{"issues":7,"cycles":2,"modules":3,"pages":5,"intakes":2}', '{"issues":0,"pages":1}']];
        $this->artisan('plane:demo-workspace',array_replace($args,['--member'=>['absent@example.test']]))->assertFailed();
        $this->assertDatabaseMissing('workspaces',['slug'=>'demo-team']);
        $this->artisan('plane:demo-workspace',$args)->assertSuccessful();
        $this->artisan('plane:demo-workspace',$args)->assertFailed();
        $workspace=DB::table('workspaces')->where('slug','demo-team')->value('id');
        $projects=DB::table('projects')->where('workspace_id',$workspace)->orderBy('identifier')->pluck('id');
        self::assertCount(2,$projects);
        foreach (['cycles'=>2,'modules'=>3,'project_pages'=>5,'issues'=>9,'intake_issues'=>2,'issue_sequences'=>9,'project_members'=>2] as $table=>$count) {
            self::assertSame($count,DB::table($table)->where('project_id',$projects[0])->count(),$table);
        }
        self::assertSame(0,DB::table('issues')->where('project_id',$projects[1])->count());
        self::assertSame(1,DB::table('project_pages')->where('project_id',$projects[1])->count());
        $this->assertDatabaseHas('workspaces',['slug'=>'rewrite-fixture']);
        DB::table('instances')->update(['is_setup_done'=>true]);
        [$cookies,$csrf]=$this->loginFixtureAccount('owner@example.test');
        $this->refreshApplication();
        $this->call('POST','/api/workspaces/demo-team/projects/'.$projects[0].'/issues/', ['name'=>'Continue'], $cookies, [],
            ['HTTP_X_CSRFTOKEN'=>$csrf,'HTTP_ACCEPT'=>'application/json'])->assertCreated()->assertJsonPath('sequence_id',10);
    }
}
