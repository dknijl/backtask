<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class SavedViewsTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    private const WORKSPACE = '/api/workspaces/rewrite-fixture';
    private const PROJECT = '00000000-0000-0000-0000-000000000014';

    public function test_saved_views_check_visibility_membership_and_actual_issue_results(): void
    {
        $this->restoreDomain();
        DB::table('users')->where('email', 'guest@example.test')->update(['password' => \App\Auth\DjangoPassword::encode('synthetic-fixture-password')]);
        DB::table('instances')->update(['is_setup_done' => true]);
        $owner = $this->loginFixtureAccount('owner@example.test');
        $guest = $this->loginFixtureAccount('guest@example.test');
        $call = function (array $account, string $method, string $url, array $body = []) {
            $this->refreshApplication();
            return $this->call($method, $url, $body, $account[0], [], ['HTTP_X_CSRFTOKEN' => $account[1], 'HTTP_ACCEPT' => 'application/json']);
        };
        $project = self::WORKSPACE.'/projects/'.self::PROJECT;
        DB::table('users')->where('email', 'owner@example.test')->update(['user_timezone' => 'Asia/Tokyo']);
        DB::table('issues')->where('name', 'Restored work item')->update(['created_at'=>'2026-10-10 18:00:00']);
        $priority = DB::table('issues')->where('name', 'Restored work item')->value('priority');
        foreach ([self::WORKSPACE, $project] as $scope) {
            $url = $scope.'/views/';
            $view = $call($owner, 'POST', $url, ['name' => '当番', 'access' => 0, 'filters' => ['priority' => [$priority]]])
                ->assertCreated()->assertJsonPath('access', 0)->assertJsonPath('query.priority__in.0', $priority)->json('id');
            $call($owner, 'GET', $url.$view)->assertOk()->assertJsonPath('display_filters.layout', $scope === $project ? 'list' : 'spreadsheet');
            $call($owner, 'GET', $url.$view.'/issues/')->assertOk()->assertJsonPath('results.0.name', 'Restored work item')
                ->assertJsonPath('results.0.project_identifier', DB::table('projects')->where('id', self::PROJECT)->value('identifier'));
            $call($owner, 'GET', $url.$view.'/issues/?state_group=completed')->assertOk()->assertJsonCount(0, 'results');
            $call($owner, 'PATCH', $url.$view, ['rich_filters' => ['and' => [['priority__in' => [$priority]], ['state_group__in' => ['completed']]]]])
                ->assertOk();
            $call($owner, 'GET', $url.$view.'/issues/')->assertOk()->assertJsonCount(0, 'results');
            $expression = ['and' => [['created_at__exact' => '2026-10-11'], ['is_draft'=>false], ['is_archived'=>false]]];
            $call($owner, 'GET', $url.$view.'/issues/?'.http_build_query(['filters'=>json_encode($expression)]))->assertOk();
            $call($owner, 'PATCH', $url.$view, ['rich_filters'=>$expression])->assertOk();
            $call($owner, 'GET', $url.$view.'/issues/')->assertOk()->assertJsonPath('results.0.name', 'Restored work item');
            $call($owner, 'PATCH', $url.$view, ['rich_filters' => []])->assertOk();
            $call($owner, 'PATCH', $url.$view, ['filters' => ['priority' => ['urgent']]])->assertOk();
            $call($owner, 'GET', $url.$view.'/issues/')->assertOk()->assertJsonCount(0, 'results');
            $call($guest, 'GET', $url)->assertOk()->assertJsonMissing(['id' => $view]);
            $call($guest, 'GET', $url.$view)->assertNotFound();
            $call($guest, 'DELETE', $url.$view)->assertNotFound();
            $call($owner, 'PATCH', $url.$view, ['access' => 1])->assertOk();
            $call($guest, 'GET', $url.$view)->assertNotFound();
            if ($scope === $project) {
                DB::table('projects')->where('id', self::PROJECT)->update(['guest_view_all_features' => true]);
                $call($guest, 'GET', $url.$view)->assertOk();
                $call($guest, 'PUT', $url.$view, ['name' => 'other'])->assertForbidden();
                $call($guest, 'POST', $scope.'/user-favorite-views/', ['view' => $view])->assertForbidden();
                $call($owner, 'POST', $scope.'/user-favorite-views/', ['view' => $view])->assertNoContent();
                $call($owner, 'GET', $url.$view)->assertOk()->assertJsonPath('is_favorite', true);
                $call($owner, 'GET', self::WORKSPACE.'/views/'.$view)->assertNotFound();
                $call($owner, 'GET', $scope.'/user-favorite-views/')->assertOk()->assertJsonCount(1);
            }
            $call($owner, 'DELETE', $url.$view)->assertNoContent();
            $call($owner, 'GET', $url.$view)->assertNotFound();
        }
        $private = $call($guest, 'POST', self::WORKSPACE.'/views/', ['name' => '自分のみ', 'access' => 0])->assertCreated()->json('id');
        $call($owner, 'GET', self::WORKSPACE.'/views/'.$private)->assertNotFound();
        DB::table('workspace_members')->where('member_id', DB::table('users')->where('email', 'guest@example.test')->value('id'))->update(['is_active' => false]);
        $call($guest, 'GET', self::WORKSPACE.'/views/'.$private)->assertForbidden();
        $call($guest, 'GET', self::WORKSPACE.'/issues/')->assertForbidden();
    }
}
