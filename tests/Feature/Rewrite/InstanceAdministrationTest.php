<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class InstanceAdministrationTest extends NativeDatabaseTestCase
{
    public function test_first_administrator_controls_settings_and_can_sign_in_as_a_member(): void
    {
        $this->getJson('/api/instances/')->assertOk()->assertJsonPath('instance.is_setup_done', false);
        $this->get('/')->assertRedirect(config('plane.admin_url'));
        $csrf = $this->getJson('/api/instances/admins/csrf/')->assertOk();
        $guest = ['plane_admin_session' => $csrf->getCookie('plane_admin_session', false)->getValue()];
        $fields = ['first_name' => 'Plane', 'email' => 'owner@example.test', 'password' => 'fixture-Octagon!Moss_7490',
            'company_name' => 'Example', 'csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $this->refreshApplication();
        $login = $this->call('POST', '/api/instances/admins/sign-up/', $fields, $guest)->assertRedirectContains('general/');
        $admin = ['plane_admin_session' => $login->getCookie('plane_admin_session', false)->getValue()];
        $user = DB::table('users')->where('email', 'owner@example.test')->first();
        $this->assertNotNull($user);
        $this->assertDatabaseHas('profiles', ['user_id' => $user->id, 'company_name' => 'Example', 'language' => 'ja']);
        $this->assertDatabaseHas('instance_admins', ['user_id' => $user->id, 'role' => 20]);
        $this->assertDatabaseHas('user_notification_preferences', ['user_id' => $user->id]);
        $this->refreshApplication();
        $this->call('GET', '/api/instances/admins/session/', [], $admin)->assertJsonPath('user.id', $user->id);
        $this->call('GET', '/api/instances/admins/', [], $admin)->assertOk()->assertJsonPath('0.user_detail.email', 'owner@example.test');
        $token = $this->call('GET', '/api/instances/admins/csrf/', [], $admin)->json('csrf_token');
        $this->refreshApplication();
        $this->call('POST', '/api/instances/admins/sign-up/', ['csrfmiddlewaretoken' => $token] + $fields, $admin)
            ->assertRedirectContains('ADMIN_ALREADY_EXIST');
        $this->assertDatabaseCount('instance_admins', 1);
        $this->refreshApplication();
        $member = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $member->getCookie('plane_form_token', false)->getValue()];
        $fields['csrfmiddlewaretoken'] = $member->json('csrf_token');
        $this->refreshApplication();
        $response = $this->call('POST', '/auth/sign-in/', $fields, $cookies)->assertRedirect();
        $cookies['plane_user_session'] = $response->getCookie('plane_user_session', false)->getValue();
        $this->refreshApplication();
        $this->call('GET', '/api/users/session/', [], $cookies)->assertJsonPath('user.id', $user->id);
        $this->call('GET', '/api/instances/configurations/', [], $cookies)->assertForbidden();
        $this->refreshApplication();
        $this->call('PATCH', '/api/instances/configurations/', ['EMAIL_HOST_PASSWORD' => 'private-fixture'], $admin, [],
            ['HTTP_X_CSRF_TOKEN' => $token])->assertOk()->assertJsonFragment(['key' => 'EMAIL_HOST_PASSWORD', 'value' => 'private-fixture']);
        $this->assertNotEquals('private-fixture', DB::table('instance_configurations')->where('key', 'EMAIL_HOST_PASSWORD')->value('value'));
        $this->refreshApplication();
        $this->call('GET', '/api/instances/configurations/', [], $admin)->assertJsonFragment(['key' => 'EMAIL_HOST_PASSWORD', 'value' => 'private-fixture']);
        $this->getJson('/api/instances/')->assertDontSee('private-fixture')->assertJsonPath('instance.is_setup_done', true);
        $this->refreshApplication();
        $this->call('POST', '/api/instances/workspaces/', ['name' => 'First workspace', 'slug' => 'first',
            'csrfmiddlewaretoken' => $token], $admin)->assertCreated()->assertJsonPath('owner.email', 'owner@example.test');
        $this->refreshApplication();
        $this->call('GET', '/api/instances/workspaces/?search=first', [], $admin)->assertOk()
            ->assertJsonPath('results.0.slug', 'first')->assertJsonPath('next_page_results', false)->assertJsonPath('total_results', 1);
        $this->call('GET', '/api/instances/workspace-slug-check/?slug=FIRST', [], $admin)->assertJsonPath('status', false);
        $this->refreshApplication();
        $this->call('GET', '/api/users/me/workspaces/', [], $cookies)->assertJsonPath('0.slug', 'first');
        $second = DB::transaction(fn () => \App\Auth\CreateAccount::withPassword('second@example.test', '!disabled', 'Second', '', ''));
        $endpoint = '/api/instances/admins/';
        $headers = ['HTTP_X_CSRF_TOKEN' => $token];
        $ownerMembership = DB::table('instance_admins')->where('user_id', $user->id)->value('id');
        $this->refreshApplication();
        $this->call('DELETE', $endpoint.$ownerMembership.'/', [], $admin, [], $headers)->assertConflict();
        $this->refreshApplication();
        $added = $this->call('POST', $endpoint, ['email' => $second->email, 'role' => 15], $admin, [], $headers)
            ->assertCreated()->assertJsonPath('user', $second->id)->json('id');
        $this->assertTrue($second->mayAdminister(\App\Auth\PlaneUser::currentInstance()));
        $this->refreshApplication();
        $this->call('DELETE', $endpoint.$added.'/', [], $admin, [], $headers)->assertNoContent();
        $this->assertFalse($second->mayAdminister(\App\Auth\PlaneUser::currentInstance()));
        Http::assertNothingSent();
    }
}
