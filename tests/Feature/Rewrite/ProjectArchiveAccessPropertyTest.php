<?php

namespace Tests\Feature\Rewrite;

use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Support\Facades\DB;

final class ProjectArchiveAccessPropertyTest extends NativeDatabaseTestCase
{
    use InteractsWithProjectMembers;

    public function test_archive_links_remain_read_only_and_restoration_requires_current_admin_access(): void
    {
        $owner = $this->actor('archive-property-owner@example.test');
        $reader = $this->actor('archive-property-reader@example.test');
        $ws = $this->requestAs($owner,'POST','/api/workspaces/',['slug'=>'archive-matrix','name'=>'Archive matrix'])
            ->assertCreated()->json('id');
        $base = '/api/workspaces/archive-matrix/projects/';
        $pid = $this->requestAs($owner,'POST',$base,['identifier'=>'ARC','name'=>'Restricted records','network'=>0])
            ->assertCreated()->json('id');
        Workspaces::addMember($ws,$reader[0],15,$owner[0]);
        Projects::addMember($ws,$pid,$reader[0],15,$owner[0]);
        $api = $base.$pid.'/';
        $mine = $this->requestAs($reader,'POST',$api.'issues/',['name'=>'My record'])->assertCreated()->json();
        $theirs = $this->requestAs($owner,'POST',$api.'issues/',['name'=>'Separate record'])->assertCreated()->json();
        $archive = $api.'archive/';
        $this->requestAs($owner,'POST',$archive)->assertNoContent();

        // Include inconsistent restored roles and independently revoked workspace/project membership.
        foreach ([5,15,20] as $workspaceRole) foreach ([5,15,20] as $projectRole) {
            foreach ([false,true] as $guestReadsAll) foreach ([0,1,2,3] as $active) {
                $wm = (bool) ($active & 1);
                $pm = (bool) ($active & 2);
                DB::table('workspace_members')->where('workspace_id',$ws)->where('member_id',$reader[0])
                    ->update(['role'=>$workspaceRole,'is_active'=>$wm]);
                DB::table('project_members')->where('project_id',$pid)->where('member_id',$reader[0])
                    ->update(['role'=>$projectRole,'is_active'=>$pm]);
                DB::table('projects')->where('id',$pid)->update(['guest_view_all_features'=>$guestReadsAll]);

                $admitted = $wm && $pm;
                $guest = $workspaceRole === 5 || $projectRole === 5;
                $admin = $admitted && ($workspaceRole === 20 || ($workspaceRole !== 5 && $projectRole === 20));
                foreach ([$mine, $theirs] as $issue) {
                    $visible = $admitted && (!$guest || $guestReadsAll || $issue['id'] === $mine['id']);
                    $response = $this->requestAs($reader,'GET','/archive-matrix/browse/ARC-'.$issue['sequence_id'].'/');
                    if ($visible) {
                        $response->assertOk()->assertViewHas('boot', static fn ($boot) =>
                            $boot['archive']['issue']->id === $issue['id'] && $boot['archive']['mayRestore'] === $admin);
                    } else {
                        $response->assertStatus($admitted ? 404 : 403)->assertDontSee($issue['name']);
                    }
                }
                $this->requestAs($reader,'PATCH',$api.'issues/'.$mine['id'].'/', ['name'=>'Changed during archive'])->assertForbidden();
                $this->requestAs($reader,'DELETE',$archive)->assertStatus($admin ? 204 : 403);
                self::assertSame(!$admin, DB::table('projects')->where('id',$pid)->value('archived_at') !== null);
                if ($admin) $this->requestAs($owner,'POST',$archive)->assertNoContent();
            }
        }
        $this->requestAs($owner,'DELETE',$archive)->assertNoContent();
        $this->requestAs($owner,'GET',$api.'issues/'.$mine['id'].'/')->assertOk()->assertJsonPath('name','My record');
    }
}
