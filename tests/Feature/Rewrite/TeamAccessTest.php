<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

final class TeamAccessTest extends NativeDatabaseTestCase
{
    private const PASSWORD = 'Tiger-Road octagon 276!';

    protected function refreshApplication(): void
    {
        $this->app?->flush();
        gc_collect_cycles();
        parent::refreshApplication();
        config(['plane.auth_rate' => '100/minute']);
    }

    private function login(string $email, bool $register = true, array $invitation = []): array
    {
        $this->refreshApplication();
        $csrf = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $cookie = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $token = $csrf->json('csrf_token');
        $this->refreshApplication();
        $response = $this->call('POST', '/auth/'.($register ? 'sign-up' : 'sign-in').'/', ['email' => $email,
            'password' => self::PASSWORD, 'csrfmiddlewaretoken' => $token] + $invitation, $cookie)->assertRedirect();
        $cookie['plane_user_session'] = $response->getCookie('plane_user_session', false)->getValue();
        $this->refreshApplication();
        $id = $this->call('GET', '/api/users/session/', [], $cookie)->assertJsonPath('user.email', $email)->json('user.id');
        return [$id, $token, $cookie];
    }

    private function asMember(array $account, string $method, string $url, array $body = []): TestResponse
    {
        $this->refreshApplication();
        return $this->call($method, $url, $body, $account[2], [], ['HTTP_X_CSRFTOKEN' => $account[1], 'HTTP_ACCEPT' => 'application/json']);
    }

    public function test_local_accounts_can_manage_team_and_project_permissions_without_any_external_service(): void
    {
        $adminCsrf = $this->getJson('/api/instances/admins/csrf/')->assertOk();
        $cookie = ['plane_admin_session' => $adminCsrf->getCookie('plane_admin_session', false)->getValue()];
        $this->call('POST', '/api/instances/admins/sign-up/', ['first_name' => '管理者', 'email' => 'owner@example.test',
            'password' => self::PASSWORD, '_token' => $adminCsrf->json('csrf_token')], $cookie)->assertRedirectContains('general');
        $owner = $this->login('owner@example.test', false);
        $member = $this->login('member@example.test');
        $outsider = $this->login('outsider@example.test');
        $teams = '/api/workspaces/';
        $team = $this->asMember($owner, 'POST', $teams, ['name' => '設計', 'slug' => 'design'])->assertCreated()->json('id');
        $this->asMember($outsider, 'POST', $teams, ['name' => '別チーム', 'slug' => 'isolated'])->assertCreated();
        $roster = $teams.'design/members/';
        $this->asMember($outsider, 'POST', $roster, ['email' => 'member@example.test', 'role' => 20])->assertForbidden();
        $memberRow = $this->asMember($owner, 'POST', $roster, ['email' => 'member@example.test', 'role' => 15])
            ->assertCreated()->json('id');
        $invite = $this->asMember($owner, 'POST', $teams.'design/invitations/', ['emails' => [['email' => 'guest@example.test', 'role' => 5]]])
            ->assertOk()->json('invite_links.0.url');
        $this->assertDatabaseCount('laravel_membership_deliveries', 0);
        parse_str(parse_url($invite, PHP_URL_QUERY), $query);
        parse_str(parse_url($invite, PHP_URL_FRAGMENT), $fragment);
        $invitations = $teams.'design/invitations/';
        $this->asMember($member, 'GET', $invitations)->assertForbidden();
        $this->asMember($member, 'DELETE', $invitations.$query['invitation_id'].'/')->assertForbidden();
        $this->asMember($owner, 'GET', $invitations)->assertJsonPath('0.email', 'guest@example.test')->assertDontSee($fragment['token']);
        $other = $this->asMember($owner, 'POST', $invitations, ['emails' => [['email' => 'revoked@example.test', 'role' => 20]]])->json('invite_links.0.url');
        parse_str(parse_url($other, PHP_URL_QUERY), $otherQuery);
        $this->asMember($owner, 'DELETE', $invitations.$otherQuery['invitation_id'].'/')->assertNoContent();
        $this->asMember($owner, 'GET', $invitations.$otherQuery['invitation_id'].'/join/')->assertNotFound();
        $reissued = $this->asMember($owner, 'POST', $invitations, ['emails' => [['email' => 'revoked@example.test', 'role' => 5]]])
            ->assertOk()->json('invite_links.0.url');
        $this->assertNotSame($other, $reissued);
        parse_str(parse_url($reissued, PHP_URL_QUERY), $reissueQuery);
        $this->asMember($owner, 'DELETE', $invitations.$reissueQuery['invitation_id'].'/')->assertNoContent();
        DB::table('instance_configurations')->where('key', 'ENABLE_SIGNUP')->update(['value' => '0']);
        $denied = $this->getJson('/auth/get-csrf-token/');
        $this->call('POST', '/auth/sign-up/', ['email' => 'guest@example.test', 'password' => self::PASSWORD,
            'csrfmiddlewaretoken' => $denied->json('csrf_token')], ['plane_form_token' => $denied->getCookie('plane_form_token', false)->getValue()])
            ->assertRedirectContains('SIGNUP_DISABLED');
        $guest = $this->login('guest@example.test', true, ['invitation_id' => $query['invitation_id'], 'invitation_token' => $fragment['token']]);
        $join = $teams.'design/invitations/'.$query['invitation_id'].'/join/';
        $this->asMember($guest, 'POST', $join, ['accepted' => true, 'token' => $fragment['token']])->assertOk();
        $this->asMember($guest, 'GET', $roster)->assertOk()->assertDontSee('member@example.test');
        $this->asMember($member, 'PATCH', $roster.$memberRow, ['role' => 20])->assertForbidden();
        $this->asMember($member, 'POST', $roster, ['email' => 'outsider@example.test', 'role' => 20])->assertForbidden();
        $projects = $teams.'design/projects/';
        $this->asMember($owner, 'POST', $projects, ['name' => 'Guest lead', 'identifier' => 'BAD', 'project_lead' => $guest[0]])->assertBadRequest();
        $project = $this->asMember($owner, 'POST', $projects, ['name' => '非公開', 'identifier' => 'SEC',
            'network' => 0, 'cycle_view' => true, 'module_view' => true])->assertCreated()->json('id');
        $base = $projects.$project.'/';
        foreach ([$member, $guest] as $account) {
            $this->asMember($account, 'GET', $projects)->assertExactJson([]);
            $this->asMember($account, 'GET', $base.'cycles/')->assertForbidden();
            $this->asMember($account, 'GET', '/design/projects/'.$project.'/cycles/')->assertForbidden();
        }
        $joinProjects = '/api/users/me/workspaces/design/projects/invitations/';
        $this->asMember($member, 'POST', $joinProjects, ['project_ids' => [$project]])->assertForbidden();
        $this->asMember($guest, 'PATCH', $base, ['network' => 2])->assertForbidden();
        $this->asMember($owner, 'PATCH', $base, ['cycle_view' => false])->assertOk()->assertJsonPath('cycle_view', false);
        $this->asMember($owner, 'GET', '/design/projects/'.$project.'/cycles/')->assertNotFound();
        $this->asMember($owner, 'PATCH', $base, ['cycle_view' => true])->assertOk();
        $public = $this->asMember($owner, 'POST', $projects, ['name' => '公開', 'identifier' => 'PUB'])->assertCreated()->json('id');
        $this->asMember($member, 'GET', $projects)->assertJsonPath('0.can_join', true);
        $this->asMember($guest, 'POST', $joinProjects, ['project_ids' => [$public]])->assertForbidden();
        $this->asMember($member, 'POST', $joinProjects, ['project_ids' => [$public, $project]])->assertForbidden();
        $this->assertDatabaseMissing('project_members', ['project_id' => $public, 'member_id' => $member[0]]);
        $this->asMember($member, 'POST', $joinProjects, ['project_ids' => [$public]])->assertCreated();
        $this->asMember($member, 'POST', $joinProjects, ['project_ids' => [$public]])->assertCreated();
        $this->asMember($member, 'GET', $projects.$public.'/')->assertOk()->assertJsonPath('member_role', 15);
        $membership = DB::table('project_members')->where('project_id', $public)->where('member_id', $member[0])->value('id');
        $this->asMember($owner, 'DELETE', $projects.$public.'/members/'.$membership.'/')->assertNoContent();
        $this->asMember($member, 'POST', $joinProjects, ['project_ids' => [$public]])->assertForbidden();
        $this->asMember($member, 'GET', $projects)->assertJsonPath('0.can_join', false);
        $members = $base.'members/';
        $this->asMember($owner, 'POST', $members, ['members' => [['member_id' => $member[0], 'role' => 15],
            ['member_id' => $outsider[0], 'role' => 15]]])->assertBadRequest();
        $this->assertDatabaseMissing('project_members', ['member_id' => $member[0], 'project_id' => $project]);
        $manager = $this->asMember($owner, 'POST', $members, ['members' => [['member_id' => $member[0], 'role' => 20]]])
            ->assertCreated()->json('0.id');
        $guestRow = $this->asMember($member, 'POST', $members, ['members' => [['member_id' => $guest[0], 'role' => 5]]])
            ->assertCreated()->json('0.id');
        $this->asMember($member, 'POST', $members, ['members' => [['member_id' => $guest[0], 'role' => 20]]])->assertBadRequest();
        $this->asMember($guest, 'GET', $members)->assertOk()->assertDontSee('owner@example.test');
        $this->asMember($guest, 'POST', $base.'cycles/', ['name' => 'Denied'])->assertForbidden();
        $group = $this->asMember($member, 'POST', $base.'cycles/', ['name' => 'Release'])->assertCreated()->json('id');
        $this->asMember($member, 'GET', '/design/projects/'.$project.'/cycles/'.$group.'/')->assertOk()->assertViewHas('boot',
            fn ($boot) => $boot['mayWrite'] && $boot['projectId'] === $project);
        $this->asMember($guest, 'GET', '/design/projects/'.$project.'/cycles/'.$group.'/')->assertForbidden();
        $item = $this->asMember($member, 'POST', $base.'issues/', ['name' => '担当範囲'])->assertCreated()->json('id');
        $this->asMember($member, 'POST', $base.'cycles/'.$group.'/cycle-issues/', ['issues' => [$item]])->assertCreated();
        DB::table('project_members')->where('id', $guestRow)->update(['role' => 20]);
        $this->asMember($guest, 'GET', $projects)->assertJsonPath('0.member_role', 5);
        $this->asMember($guest, 'GET', $teams.'design/cycles/')->assertJsonPath('0.total_issues', 0);
        $this->asMember($guest, 'GET', $base.'cycles/')->assertJsonPath('0.total_issues', 0);
        $this->asMember($guest, 'PATCH', $base, ['network' => 2])->assertForbidden();
        $this->asMember($guest, 'GET', $base.'issues/'.$item.'/')->assertStatus(404);
        DB::table('project_members')->where('id', $guestRow)->update(['role' => 5]);
        $this->asMember($guest, 'DELETE', $members.$manager.'/')->assertForbidden();
        $this->asMember($owner, 'PATCH', $members.$manager.'/', ['role' => 15])->assertOk();
        $this->asMember($member, 'POST', $members, ['members' => [['member_id' => $guest[0], 'role' => 5]]])->assertForbidden();
        $this->asMember($owner, 'POST', $members.'leave/')->assertBadRequest();
        $this->asMember($owner, 'DELETE', $members.$guestRow.'/')->assertNoContent();
        $this->asMember($guest, 'GET', $base.'cycles/')->assertForbidden();
        $private = $this->asMember($member, 'POST', $projects, ['name' => '担当', 'identifier' => 'LEAD', 'network' => 0])->assertCreated()->json('id');
        $this->asMember($owner, 'DELETE', $roster.$memberRow.'/')->assertBadRequest();
        $this->asMember($owner, 'PATCH', $roster.$memberRow.'/', ['role' => 5])->assertBadRequest();
        $this->asMember($owner, 'POST', $joinProjects, ['project_ids' => [$private]])->assertCreated();
        $this->asMember($owner, 'DELETE', $roster.$memberRow.'/')->assertNoContent();
        $this->asMember($member, 'GET', '/design/projects/'.$project.'/cycles/')->assertForbidden();
        $this->asMember($member, 'GET', $roster)->assertForbidden();
        $this->assertDatabaseHas('workspace_members', ['workspace_id' => $team, 'member_id' => $member[0], 'is_active' => false]);
    }
}
