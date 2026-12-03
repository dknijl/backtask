<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class IssueLifecycleTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_archiving_requires_a_finished_issue_and_separates_member_and_guest_access(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        $owner = $this->loginFixtureAccount('owner@example.test');
        DB::table('users')->where('email', 'guest@example.test')->update(['password' => \App\Auth\DjangoPassword::encode('synthetic-fixture-password')]);
        $guest = $this->loginFixtureAccount('guest@example.test');
        $call = function (array $actor, string $method, string $url, array $body = []) {
            $this->refreshApplication();
            return $this->call($method, $url, $body, $actor[0], [], ['HTTP_X_CSRFTOKEN' => $actor[1], 'HTTP_ACCEPT' => 'application/json']);
        };
        $project = '/api/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014';
        $id = '00000000-0000-0000-0000-00000000001e';
        $issue = $project.'/issues/'.$id.'/';
        $archive = $issue.'archive/';
        $call($owner, 'POST', $archive)->assertStatus(400);
        $this->assertDatabaseCount('issue_activities', 0);
        $call($owner, 'PATCH', $issue, ['state_id' => '00000000-0000-0000-0000-000000000016'])->assertNoContent();
        $call($guest, 'POST', $archive)->assertForbidden();
        $call($owner, 'POST', $project.'/bulk-archive-issues/', ['issue_ids' => [$id, '00000000-0000-0000-0000-0000000000ff']])->assertNotFound();
        $call($owner, 'POST', $archive)->assertOk()->assertJsonPath('archived_at', today()->toDateString());
        $call($owner, 'GET', $issue)->assertOk()->assertJsonPath('archived_at', today()->toDateString());
        $call($owner, 'PATCH', $issue, ['name' => 'Cannot edit archived issue'])->assertNotFound();
        $call($owner, 'GET', $project.'/archived-issues/')->assertJsonPath('results.0.id', $id);
        $call($owner, 'GET', $archive)->assertJsonPath('id', $id);
        $call($guest, 'GET', $archive)->assertForbidden();
        $call($guest, 'GET', $project.'/deleted-issues/')->assertExactJson([]);
        $call($owner, 'GET', $project.'/deleted-issues/')->assertExactJson([$id]);
        $call($owner, 'DELETE', $archive)->assertNoContent();
        $call($owner, 'GET', $issue)->assertOk();
        $call($guest, 'DELETE', $issue)->assertForbidden();
        $this->deleteJson(str_replace('/api/', '/api/v1/', $issue), [], ['X-Api-Key' => 'fixture-key-owner'])->assertNoContent();
        $call($owner, 'GET', $issue)->assertNotFound();
        $this->assertDatabaseCount('issue_sequences', 1);
        self::assertNotNull(DB::table('issues')->where('id', $id)->value('deleted_at'));
        $this->assertDatabaseHas('issue_activities', ['issue_id' => $id, 'verb' => 'deleted']);
        $this->assertDatabaseHas('issue_activities', ['issue_id' => $id, 'field' => 'archived_at', 'new_value' => today()->toDateString()]);
    }
}
