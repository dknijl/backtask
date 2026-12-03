<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class BacktaskTeamsTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_team_scope_overlapping_grants_direct_join_and_promotion(): void
    {
        $owner = $this->actor('team-owner@example.test');
        $direct = $this->actor('team-direct@example.test');
        $member = $this->actor('team-member@example.test');
        $promoted = $this->actor('team-promoted@example.test');
        $guest = $this->actor('team-guest@example.test');
        $ws = $this->requestAs($owner,'POST','/api/workspaces/',['name'=>'Teams','slug'=>'teams-test'])->assertCreated()->json('id');
        $api = '/api/workspaces/teams-test/';
        foreach ([$direct,$member,$promoted] as $person) Workspaces::addMember($ws,$person[0],15,$owner[0]);
        Workspaces::addMember($ws,$guest[0],5,$owner[0]);
        $project = $this->requestAs($owner,'POST',$api.'projects/',['name'=>'Public','identifier'=>'TEAM','network'=>2])->assertCreated()->json('id');
        $private = $this->requestAs($owner,'POST',$api.'projects/',['name'=>'Private name','identifier'=>'PRIV','network'=>0])->assertCreated()->json('id');
        $base = $api.'backtask-teams/';
        $this->requestAs($owner,'PATCH',$api.'backtask-mode/',['enabled'=>false])->assertOk();
        $this->requestAs($owner,'GET',$base)->assertNotFound();
        $this->requestAs($owner,'PATCH',$api.'backtask-mode/',['enabled'=>true])->assertOk();
        $this->requestAs($guest,'GET',$base)->assertForbidden();
        $this->requestAs($member,'POST',$base,['name'=>'Test','members'=>[],'projects'=>[]])->assertForbidden();
        $this->requestAs($owner,'POST',$base,['name'=>'Hidden','members'=>[],'projects'=>[$private]])->assertCreated();
        $this->requestAs($member,'GET',$base)->assertOk()->assertDontSee($private)->assertDontSee('Private name');
        $people = [$direct[0],$member[0],$promoted[0],$guest[0]];
        $input = ['name'=>'Development','members'=>$people,'projects'=>[$project]];
        $team = $this->requestAs($owner,'POST',$base,$input)->assertCreated()->json('id');
        $this->requestAs($owner,'POST',$base,$input)->assertConflict();
        $input['name'] = 'QA';
        $other = $this->requestAs($owner,'POST',$base,$input)->assertCreated()->json('id');
        $this->requestAs($member,'GET',$api.'projects/'.$project.'/shared-files/')->assertOk();
        $rows = fn() => DB::table('project_members')->where('project_id',$project)->whereNull('deleted_at')->where('is_active',true);
        self::assertEquals(5,$rows()->where('member_id',$guest[0])->value('role'));
        $this->requestAs($direct,'POST','/api/users/me/workspaces/teams-test/projects/invitations/',['project_ids'=>[$project]])->assertCreated();
        $promotedId = $rows()->where('member_id',$promoted[0])->value('id');
        $this->requestAs($owner,'PATCH',$api.'projects/'.$project.'/members/'.$promotedId.'/', ['role'=>20])->assertOk();
        $this->requestAs($owner,'DELETE',$base.$team)->assertNoContent();
        $this->requestAs($member,'GET',$api.'projects/'.$project.'/shared-files/')->assertOk();
        $input['members'] = [];
        $this->requestAs($owner,'PATCH',$base.$other,$input)->assertOk();
        $this->requestAs($member,'GET',$api.'projects/'.$project.'/shared-files/')->assertForbidden();
        self::assertEquals(20,$rows()->where('member_id',$promoted[0])->value('role'));
        self::assertEquals(15,$rows()->where('member_id',$direct[0])->value('role'));
    }
}
