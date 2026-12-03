<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Support\Facades\DB;

final class AccountScreensTest extends NativeDatabaseTestCase
{
    use SignsInFixtureAccount;

    public function test_account_tabs_and_notifications_use_the_current_member(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        [$owner, $token] = $this->loginFixtureAccount('owner@example.test');
        $this->refreshApplication();
        $this->withoutVite();
        foreach (['general', 'preferences', 'notifications', 'security'] as $tab) {
            $this->call('GET', "/settings/profile/$tab/", [], $owner)->assertOk()->assertViewHas('boot',
                fn ($data) => $data['screen'] === 'profile' && $data['section'] === $tab);
        }
        $this->call('GET', '/onboarding/', [], $owner)->assertOk()->assertViewHas('boot', fn ($data) => $data['screen'] === 'onboarding');
        $id = DB::table('users')->where('email', 'owner@example.test')->value('id');
        $prefs = DB::table('user_notification_preferences')->where('user_id', $id)->whereNull('workspace_id')->whereNull('project_id')->whereNull('deleted_at');
        $prefs->delete();
        $this->call('GET', '/api/users/me/notification-preferences/', [], $owner)->assertOk()
            ->assertJsonPath('mention', true)->assertJsonPath('comment', true)->assertJsonPath('issue_completed', true);
        $this->assertSame(1, $prefs->count());
        $this->call('PATCH', '/api/users/me/notification-preferences/', ['mention' => false], $owner, [], ['HTTP_X_CSRFTOKEN' => $token])
            ->assertOk()->assertJsonPath('mention', false)->assertJsonPath('user', $id);
        $this->refreshApplication();
        $this->call('GET', '/api/users/me/notification-preferences/', [], $owner)->assertJsonPath('mention', false);
        $this->refreshApplication();
        $this->getJson('/api/users/me/notification-preferences/')->assertUnauthorized();
    }

    public function test_account_recovery_and_password_routes_follow_profile_progress(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        $this->withoutVite();
        foreach (['forgot-password', 'reset-password'] as $screen) {
            $this->get("/accounts/$screen/")->assertOk()->assertViewHas('boot', fn ($boot) => $boot['screen'] === $screen);
        }
        $this->get('/accounts/set-password/')->assertRedirectContains('next_path=');
        [$member] = $this->loginFixtureAccount('owner@example.test');
        $this->refreshApplication();
        $this->withoutVite();
        $id = DB::table('users')->where('email', 'owner@example.test')->value('id');
        DB::table('profiles')->where('user_id', $id)->update(['is_onboarded' => false, 'onboarding_step' => '{}']);
        $this->call('GET', '/accounts/forgot-password/', [], $member)->assertRedirect('/onboarding/');
        $this->call('GET', '/accounts/set-password/', [], $member)->assertOk()->assertViewHas('boot', fn ($boot) => $boot['screen'] === 'set-password');
        DB::table('profiles')->where('user_id', $id)->update(['is_onboarded' => true]);
        foreach (['onboarding', 'accounts/forgot-password', 'accounts/reset-password', 'accounts/set-password'] as $page) {
            $this->call('GET', "/$page/", [], $member)->assertRedirect('/rewrite-fixture/');
        }
        DB::table('users')->where('id', $id)->update(['is_password_autoset' => true]);
        $this->refreshApplication();
        $this->withoutVite();
        $this->call('GET', '/accounts/set-password/', [], $member)->assertOk()->assertViewHas('boot', fn ($boot) => $boot['screen'] === 'set-password');
    }

    public function test_space_password_signin_accepts_mounted_and_relative_board_paths(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        config(['plane.space_url' => 'https://space.example.test/plane/public/space/', 'plane.space_path' => 'public/space']);
        $csrf = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $fields = ['csrfmiddlewaretoken' => $csrf->json('csrf_token'), 'email' => 'owner@example.test',
            'password' => 'synthetic-fixture-password'];
        $board = '/issues/rewrite-public-fixture/?board=kanban&peekId=selected#activity';
        foreach ([$board, '/public/space'.$board, '/plane/public/space'.$board] as $path) {
            $this->call('POST', '/auth/spaces/sign-in/', $fields + ['next_path' => $path], $cookies)
                ->assertRedirect('https://space.example.test/plane/public/space'.$board);
        }
        $this->call('POST', '/auth/spaces/sign-in/', $fields + ['next_path' => '//elsewhere.invalid'], $cookies)
            ->assertRedirect('https://space.example.test/plane/public/space/');
    }

    public function test_space_signout_keeps_the_public_board_return_path(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        [$cookies, $token] = $this->loginFixtureAccount('owner@example.test');
        $path = '/spaces/issues/rewrite-public-fixture/?board=kanban';
        $base = rtrim(config('plane.space_url'), '/');
        $this->call('POST', '/auth/spaces/sign-out/', ['csrfmiddlewaretoken' => $token, 'next_path' => $path], $cookies)
            ->assertRedirect($base.'/?'.http_build_query(['next_path' => $path]));
        $this->refreshApplication();
        $this->call('GET', '/api/users/session/', [], $cookies)->assertJsonPath('is_authenticated', false);
        $this->call('POST', '/auth/spaces/sign-out/', ['csrfmiddlewaretoken' => $token, 'next_path' => '//elsewhere.invalid'], $cookies)
            ->assertRedirect(config('plane.space_url'));
    }

    public function test_deactivation_protects_last_admin_and_revokes_old_sessions(): void
    {
        $this->restoreDomain();
        DB::table('instances')->update(['is_setup_done' => true]);
        [$owner, $token] = $this->loginFixtureAccount('owner@example.test');
        $this->refreshApplication();
        $this->call('DELETE', '/api/users/me/', [], $owner, [], ['HTTP_X_CSRFTOKEN' => $token])->assertBadRequest();
        DB::table('users')->where('email', 'guest@example.test')->update(['password' => \App\Auth\DjangoPassword::encode('synthetic-fixture-password')]);
        [$guest, $proof] = $this->loginFixtureAccount('guest@example.test');
        [$otherBrowser] = $this->loginFixtureAccount('guest@example.test');
        $this->refreshApplication();
        $this->call('DELETE', '/api/users/me/', [], $guest, [], ['HTTP_X_CSRFTOKEN' => $proof])->assertNoContent();
        $this->refreshApplication();
        $this->call('GET', '/api/users/session/', [], $guest)->assertJsonPath('is_authenticated', false);
        $this->assertDatabaseHas('laravel_account_notices', ['kind' => 'deactivated', 'recipient' => 'guest@example.test']);
        $this->assertDatabaseHas('users', ['email' => 'guest@example.test', 'is_active' => false]);
        DB::table('users')->where('email','guest@example.test')->update(['is_active'=>true]);
        $this->refreshApplication();
        $this->call('GET', '/api/users/session/', [], $otherBrowser)->assertJsonPath('is_authenticated',false);
    }
}
