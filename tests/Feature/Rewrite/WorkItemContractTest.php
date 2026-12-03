<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class WorkItemContractTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    private const ITEMS = '/api/v1/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014/work-items/';
    private const DONE = '00000000-0000-0000-0000-000000000016';

    protected function setUp(): void
    {
        parent::setUp();
        $this->restoreDomain();
    }

    public function test_restored_owner_and_guest_match_django_responses_on_both_aliases(): void
    {
        $reads = json_decode(file_get_contents(base_path('docs/rewrite-inventory/reference/work-item-reads.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($reads as $read) {
            foreach (['work-items', 'issues'] as $alias) {
                $url = str_replace('/work-items/', "/$alias/", $read['path']);
                $this->getJson($url, ['X-Api-Key' => 'fixture-key-'.$read['caller']])
                    ->assertStatus($read['status'])->assertExactJson($read['body']);
            }
        }
    }

    public function test_mutations_commit_the_issue_sequence_and_history_together(): void
    {
        $owner = ['X-Api-Key' => 'fixture-key-owner'];
        $guest = ['X-Api-Key' => 'fixture-key-guest'];
        $this->postJson(self::ITEMS, ['name' => 'Forbidden'], $guest)->assertForbidden();
        $this->assertDatabaseCount('issue_sequences', 1);
        $this->assertDatabaseCount('issue_activities', 0);
        $created = $this->postJson(self::ITEMS, ['name' => 'Native work item'], $owner)->assertCreated()->assertJsonPath('sequence_id', 2);
        $id = $created->json('id');
        $url = self::ITEMS.$id.'/';
        $this->patchJson($url, ['state' => '00000000-0000-0000-0000-000000000099'], $owner)->assertStatus(400);
        $this->assertDatabaseCount('issue_activities', 1);
        $this->patchJson($url, ['state' => self::DONE], $owner)->assertOk()->assertJsonPath('state', self::DONE);
        $this->assertDatabaseHas('issue_sequences', ['issue_id' => $id, 'sequence' => 2]);
        $this->assertDatabaseHas('issue_activities', ['issue_id' => $id, 'new_value' => 'Done', 'old_value' => 'Backlog', 'field' => 'state']);
        $this->assertNotNull(DB::table('issues')->where('id', $id)->value('completed_at'));
        DB::table('project_members')->where('member_id', $created->json('created_by'))->update(['is_active' => false]);
        $this->getJson($url, $owner)->assertForbidden();
    }

    public function test_guest_issue_relationships_only_reference_visible_parents_and_children(): void
    {
        $guest = DB::table('users')->where('email', 'guest@example.test')->first();
        DB::table('users')->where('id', $guest->id)->update(['password' => \App\Auth\DjangoPassword::encode('synthetic-fixture-password')]);
        DB::table('instances')->update(['is_setup_done' => true]);
        [$cookies] = $this->loginFixtureAccount($guest->email);
        $parent = (array) DB::table('issues')->first();
        $child = array_replace($parent, ['id' => (string) \Illuminate\Support\Str::uuid(), 'sequence_id' => 2,
            'parent_id' => $parent['id'], 'created_by_id' => $guest->id]);
        $hidden = array_replace($parent, ['id' => (string) \Illuminate\Support\Str::uuid(), 'sequence_id' => 3, 'parent_id' => $child['id']]);
        DB::table('issues')->insert([$child, $hidden]);
        $this->getJson(self::ITEMS.$child['id'].'/', ['X-Api-Key' => 'fixture-key-guest'])->assertOk()->assertJsonPath('parent', null);
        $this->call('GET', '/api/workspaces/rewrite-fixture/issues/', [], $cookies)->assertOk()->assertJsonCount(1, 'results')
            ->assertJsonPath('results.0.parent_id', null)->assertJsonPath('results.0.sub_issues_count', 0);
        $this->call('GET', '/api/workspaces/rewrite-fixture/issues/?parent='.$parent['id'], [], $cookies)
            ->assertOk()->assertJsonCount(0, 'results');
        DB::table('projects')->where('id', $parent['project_id'])->update(['guest_view_all_features' => true]);
        $this->getJson(self::ITEMS.$child['id'].'/', ['X-Api-Key' => 'fixture-key-guest'])->assertOk()->assertJsonPath('parent', $parent['id']);
    }
}
