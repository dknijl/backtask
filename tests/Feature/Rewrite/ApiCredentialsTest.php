<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class ApiCredentialsTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_personal_tokens_are_revealed_once_and_follow_the_owners_current_project_permissions(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        [$cookies, $csrf] = $this->loginFixtureAccount('owner@example.test');
        $url = '/api/users/api-tokens/';
        $items = '/api/v1/workspaces/rewrite-fixture/projects/00000000-0000-0000-0000-000000000014/work-items/';
        $input = ['label' => 'local automation', 'description' => 'team'];
        $headers = ['HTTP_X_CSRFTOKEN' => $csrf, 'HTTP_ACCEPT' => 'application/json'];
        $this->call('POST', $url, $input, $cookies)->assertForbidden();
        $created = $this->call('POST', $url, $input, $cookies, [], $headers)->assertCreated();
        $token = $created->json('token');
        self::assertMatchesRegularExpression('/^plane_api_[a-f0-9]{32}$/D', $token);
        $secret = ['X-Api-Key' => $token];
        $id = $created->json('id');
        $this->call('GET', $url, [], $cookies)->assertOk()->assertJsonMissingPath('0.token');
        $this->call('PATCH', $url.$id, ['label' => 'renamed'], $cookies, [], $headers)->assertOk()->assertJsonMissingPath('token');
        $other = DB::table('api_tokens')->where('label', 'guest')->value('id');
        foreach (['GET', 'PATCH', 'DELETE'] as $method) {
            $this->call($method, $url.$other, [], $cookies, [], $headers)->assertNotFound();
        }
        $this->getJson($items, $secret)->assertOk()->assertJsonCount(1, 'results');
        $member = DB::table('project_members')->where('member_id', $created->json('user'));
        $member->update(['is_active' => false]);
        $this->getJson($items, $secret)->assertForbidden();
        $member->update(['is_active' => true]);
        $this->call('DELETE', $url.$id, [], $cookies, [], $headers)->assertNoContent();
        $this->getJson($items, $secret)->assertForbidden();
        $expired = $this->call('POST', $url, ['expired_at' => '2020-01-01T00:00:00Z'], $cookies, [], $headers)->assertCreated();
        $this->getJson($items, ['X-Api-Key' => $expired->json('token')])->assertForbidden();
        $this->call('GET', $url.$expired->json('id'), [], $cookies)->assertOk()->assertJsonPath('is_active', false);
        $this->call('GET', $url, [], [], [], ['HTTP_X_API_KEY' => 'fixture-key-owner'])->assertUnauthorized();
    }
}
