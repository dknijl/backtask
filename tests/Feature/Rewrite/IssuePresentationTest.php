<?php

namespace Tests\Feature\Rewrite;

use App\Auth\DjangoPassword;
use Illuminate\Support\Facades\DB;

final class IssuePresentationTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    private const PROJECT = '00000000-0000-0000-0000-000000000014';
    private const BASE = '/api/workspaces/rewrite-fixture/projects/'.self::PROJECT.'/';

    public function test_browser_preferences_membership_and_readable_safe_description(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        DB::table('users')->where('email', 'guest@example.test')->update(['password' => DjangoPassword::encode('synthetic-fixture-password')]);
        $owner = $this->loginFixtureAccount('owner@example.test');
        $guest = $this->loginFixtureAccount('guest@example.test');
        $send = function (array $account, string $method, string $path, array $fields = []) {
            $this->refreshApplication();
            return $this->call($method, $path, $fields, $account[0], [], [
                'HTTP_X_CSRFTOKEN' => $account[1], 'HTTP_ACCEPT' => 'application/json',
            ]);
        };
        $me = $send($owner, 'GET', self::BASE.'project-members/me/')->assertOk()
            ->assertJsonPath('project.id', self::PROJECT)->assertJsonPath('role', 20)->json('member.id');
        $prefs = self::BASE.'user-properties/';
        $send($owner, 'GET', $prefs)->assertOk()->assertJsonPath('user', $me);
        $send($owner, 'PATCH', $prefs, ['display_filters' => ['layout' => 'kanban']])->assertOk();
        $send($owner, 'GET', $prefs)->assertJsonPath('display_filters.layout', 'kanban');
        $send($guest, 'GET', $prefs)->assertOk()->assertJsonPath('display_filters.layout', 'list');
        $send($owner, 'PATCH', $prefs, ['user' => $me])->assertStatus(400);
        $id = $send($owner, 'POST', self::BASE.'issues/', [
            'name' => 'Issue presentation', 'assignee_ids' => [$me],
            'description_html' => '<p><strong>Keep formatting</strong> for this work item.</p>',
        ])->assertCreated()->json('id');
        $url = self::BASE.'issues/'.$id.'/';
        $send($owner, 'GET', $url)->assertOk()->assertJsonPath('description_editable', true)
            ->assertJsonPath('description_display_html', '<p><strong>Keep formatting</strong> for this work item.</p>');
        $versions = self::BASE.'work-items/'.$id.'/description-versions/';
        $version = $send($owner, 'GET', $versions)->assertOk()->assertJsonPath('total_count', 1)->json('results.0.id');
        $send($owner, 'PATCH', $url, ['description_html' => '<p>Second revision</p>'])->assertNoContent();
        $send($owner, 'GET', $versions)->assertOk()->assertJsonPath('total_count', 1);
        $send($owner, 'GET', $versions.$version.'/')->assertOk()->assertJsonPath('description_display_html', '<p>Second revision</p>');
        $send($guest, 'GET', $versions.$version.'/')->assertNotFound();
        $send($owner, 'GET', $url.'meta/')->assertOk()->assertJsonPath('sequence_id', 2);
        $child = $send($owner, 'POST', self::BASE.'issues/', ['name' => 'Child work item'])->assertCreated()->json('id');
        DB::table('issues')->where('id', $child)->update(['parent_id' => $id]);
        $links = ['Relates' => 'relates_to', 'Dependency' => 'blocked_by'];
        foreach ($links as $name => $kind) {
            $target = $send($owner, 'POST', self::BASE.'issues/', ['name' => $name])->assertCreated()->json('id');
            DB::table('issue_relations')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
                'issue_id' => $id, 'related_issue_id' => $target, 'relation_type' => $kind, 'workspace_id' => DB::table('issues')->where('id', $id)->value('workspace_id'),
                'project_id' => self::PROJECT]);
        }
        $send($owner, 'GET', $url.'sub-issues/')->assertOk()->assertJsonPath('sub_issues.0.id', $child);
        $send($guest, 'GET', $url.'sub-issues/')->assertNotFound();
        $send($owner, 'GET', $url.'issue-relation/')->assertOk()->assertJsonPath('blocked_by.0.name', 'Dependency')
            ->assertJsonPath('relates_to.0.name', 'Relates');
        $send($owner, 'GET', self::BASE.'issues/'.$target.'/issue-relation/')->assertOk()->assertJsonPath('blocking.0.id', $id);
        $send($guest, 'GET', $url.'issue-relation/')->assertNotFound();
        foreach (['', '&assignees='.$me, '&created_by='.$me, '&subscriber='.$me] as $extra) {
            $default = $send($owner, 'GET', '/api/workspaces/rewrite-fixture/issues/?layout=list&order_by=-created_at&sub_issue=false&filters=%7B%7D&cursor=100:0:0&per_page=100'.$extra)->assertOk()->json('results');
            $this->assertContains($id, array_column($default, 'id'));
            $this->assertNotContains($child, array_column($default, 'id'));
        }
        DB::table('issues')->where('id', $id)->update(['description_json' => '{"type":"doc","content":[]}',
            'description_html' => '<p>Stored <strong>formatting</strong></p><script>unused()</script>']);
        $storedDocument = DB::table('issues')->where('id', $id)->value('description_json');
        $send($owner, 'GET', $url)->assertOk()->assertJsonPath('description_editable', false)
            ->assertJsonPath('description_display_html', '<p>Stored <strong>formatting</strong></p>');
        $send($owner, 'PATCH', $url, ['description_html' => '<p>New</p>'])->assertStatus(409);
        $send($owner, 'PATCH', $url, ['name' => 'Renamed'])->assertNoContent();
        $this->assertSame($storedDocument, DB::table('issues')->where('id', $id)->value('description_json'));
        $send($owner, 'GET', self::BASE.'issues/?issue_search=Renamed&assignees='.$me)->assertOk()->assertJsonPath('results.0.id', $id);
        $send($guest, 'GET', self::BASE.'issues/?assignees='.$me)->assertOk()->assertJsonCount(0, 'results');
        $send($guest, 'GET', '/rewrite-fixture/projects/'.self::PROJECT.'/issues/?issue='.$id)->assertNotFound();
        $send($owner, 'GET', $url.'subscribe/')->assertOk()->assertJsonPath('subscribed', true);
        $send($owner, 'DELETE', $url.'subscribe/')->assertNoContent();
        $send($owner, 'GET', $url.'subscribe/')->assertOk()->assertJsonPath('subscribed', false);
        $send($owner, 'POST', $url.'subscribe/')->assertCreated()->assertJsonPath('subscriber', $me);
        $send($owner, 'POST', $url.'subscribe/')->assertStatus(400);
        $send($owner, 'GET', $url.'subscribe/')->assertJsonPath('subscribed', true);
        $send($guest, 'GET', $url.'subscribe/')->assertNotFound();
        $send($guest, 'POST', $url.'subscribe/')->assertNotFound();
        $send($owner, 'DELETE', $url.'subscribe/')->assertNoContent();
        $send($owner, 'GET', $url.'subscribe/')->assertJsonPath('subscribed', false);
        $commentId = $send($owner, 'POST', $url.'comments/', ['comment_html' => '<p>Discussion</p>'])->assertCreated()->json('id');
        $commentUrl = $url.'comments/'.$commentId.'/';
        $descriptionId = DB::table('issue_comments')->where('id', $commentId)->value('description_id');
        $this->assertNotNull($descriptionId);
        $send($owner, 'PATCH', $commentUrl, ['comment_html' => '<p class="editor-paragraph-block"><strong>Discussion</strong></p>'])->assertOk()
            ->assertJsonPath('mayEdit', true);
        $this->assertSame('<p class="editor-paragraph-block"><strong>Discussion</strong></p>', DB::table('descriptions')->where('id', $descriptionId)->value('description_html'));
        DB::table('descriptions')->where('id', $descriptionId)->update(['description_binary' => 'restored']);
        $send($owner, 'GET', $commentUrl)->assertJsonPath('mayEdit', false);
        $send($owner, 'PATCH', $commentUrl, ['comment_html' => '<p>Replacement</p>'])->assertStatus(409);
        DB::table('descriptions')->where('id', $descriptionId)->update(['description_binary' => null]);
        $stored = '{"type":"doc","content":[{"type":"customBlock"}]}';
        DB::table('issue_comments')->where('id', $commentId)->update(['comment_json' => $stored]);
        $stored = DB::table('issue_comments')->where('id', $commentId)->value('comment_json');
        $send($owner, 'GET', $commentUrl)->assertOk()->assertJsonPath('mayEdit', false)->assertJsonPath('mayDelete', true);
        $send($owner, 'PATCH', $commentUrl, ['comment_html' => '<p>Replacement</p>'])->assertStatus(409);
        $this->assertSame($stored, DB::table('issue_comments')->where('id', $commentId)->value('comment_json'));
        $send($owner, 'PATCH', $commentUrl, ['access' => 'EXTERNAL'])->assertOk();
        $activity = $send($owner, 'GET', $url.'history/?activity_type=issue-property')->assertOk()->json();
        $this->assertContains('name', array_column($activity, 'field'));
        $this->assertNotContains('comment', array_column($activity, 'field'));
        $send($owner, 'GET', $url.'history/?activity_type=issue-comment')->assertOk()->assertJsonPath('0.comment_stripped', 'Discussion');
        $this->assertCount(count($activity) + 1, $send($owner, 'GET', $url.'history/')->assertOk()->json());
        $send($guest, 'GET', $url.'history/')->assertNotFound();
        DB::table('issues')->where('id', $id)->update(['archived_at' => now()]);
        $send($owner, 'GET', $url.'history/')->assertOk();
        $send($guest, 'GET', $url.'history/')->assertNotFound();
        DB::table('project_members')->where('member_id', $me)->update(['is_active' => false]);
        $send($owner, 'GET', $url.'history/')->assertForbidden();
        $send($owner, 'GET', $prefs)->assertForbidden();
        $send($owner, 'GET', self::BASE.'project-members/me/')->assertForbidden();
    }
}
