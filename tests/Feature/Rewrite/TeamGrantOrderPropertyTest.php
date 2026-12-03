<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Workspaces;

final class TeamGrantOrderPropertyTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_the_union_of_active_teams_and_direct_grants_is_independent_of_their_order(): void
    {
        // Multiple releases can occur within the timestamp precision of a restored installation.
        $this->freezeTime();
        $owner = $this->actor('team-order-owner@example.test');
        $workspace = $this->requestAs($owner, 'POST', '/api/workspaces/', ['name'=>'Team orders','slug'=>'team-orders'])
            ->assertCreated()->json('id');
        $api = '/api/workspaces/team-orders/';
        $people = [];
        $directAt = [];
        foreach ([5, 15] as $role) {
            $user = $this->actor("team-only-$role@example.test");
            Workspaces::addMember($workspace, $user[0], $role, $owner[0]);
            $people[$user[0]] = $role;
        }
        for ($gap = 0; $gap <= 4; $gap++) {
            foreach ([15, 20] as $directRole) {
                $user = $this->actor("direct-$gap-$directRole@example.test");
                Workspaces::addMember($workspace, $user[0], 15, $owner[0]);
                $people[$user[0]] = 15;
                $directAt[$gap][$user[0]] = $directRole;
            }
        }
        // An uppercase letter grants a team, its lowercase counterpart revokes it.
        // These are all interleavings that keep each team's grant before its revocation.
        foreach (['AaBb', 'ABab', 'ABba', 'BbAa', 'BAba', 'BAab'] as $number => $order) {
            $project = $this->requestAs($owner, 'POST', $api.'projects/', ['name'=>$order,'identifier'=>'T'.$number])
                ->assertCreated()->json('id');
            $members = $api.'projects/'.$project.'/members/';
            $teams = $api.'backtask-teams/';
            $active = $direct = [];
            for ($gap = 0; $gap <= 4; $gap++) {
                $admissions = [];
                foreach ($directAt[$gap] as $id => $role) {
                    $admissions[] = ['member_id'=>$id,'role'=>$role];
                    $direct[$id] = $role;
                }
                $this->requestAs($owner,'POST',$members,['members'=>$admissions])->assertCreated();
                $this->assertRoster($owner,$members,$people,$direct,$active !== [],$order." gap $gap");
                if ($gap === 4) break;
                $event = $order[$gap];
                $team = strtoupper($event);
                $input = ['name'=>$order.'-'.$team,'members'=>array_keys($people),'projects'=>[$project]];
                if ($event === $team) {
                    $active[$team] = $this->requestAs($owner,'POST',$teams,$input)->assertCreated()->json('id');
                } else {
                    if ($team === 'A') {
                        $this->requestAs($owner,'DELETE',$teams.$active[$team].'/')->assertNoContent();
                    } else {
                        $input['projects'] = [];
                        $this->requestAs($owner,'PATCH',$teams.$active[$team].'/',$input)->assertOk();
                    }
                    unset($active[$team]);
                }
                $this->assertRoster($owner,$members,$people,$direct,$active !== [],$order." after $event");
            }
        }
    }

    private function assertRoster(array $owner, string $path, array $people, array $direct, bool $teamGrant, string $phase): void
    {
        $actual = $this->requestAs($owner,'GET',$path)->assertOk()->json();
        $roles = [];
        foreach ($actual as $row) $roles[$row['member']['id']] = $row['role'];
        self::assertCount(count($actual), $roles, "Duplicate membership in $phase");
        foreach ($people as $id => $teamRole) {
            self::assertSame($direct[$id] ?? ($teamGrant ? $teamRole : null), $roles[$id] ?? null, $phase);
        }
    }
}
