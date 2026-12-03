<?php

namespace Tests\Feature\Rewrite;

use App\Auth\CreateAccount;
use App\Auth\DjangoPassword;
use Illuminate\Support\Facades\DB;

final class MemberProfileTest extends NativeDatabaseTestCase
{
    public function test_native_profile_round_trip_and_account_data_are_bound_to_the_member(): void
    {
        $password = 'Forest!Concrete9Target';
        $user = DB::transaction(fn () => CreateAccount::withPassword('member@example.test', DjangoPassword::encode($password), '', '', ''));
        DB::table('instances')->update(['is_setup_done' => true]);
        $csrf = $this->getJson('/auth/get-csrf-token/');
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $proof = ['csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $login = $this->call('POST', '/auth/sign-in/', $proof + ['email' => $user->email, 'password' => $password], $cookies);
        $cookies['plane_user_session'] = $login->getCookie('plane_user_session', false)->getValue();
        $this->refreshApplication();
        $this->call('PATCH', '/api/users/me/', $proof + ['first_name' => 'メンバー', 'display_name' => '担当者',
            'user_timezone' => 'Asia/Tokyo', 'is_staff' => true, 'email' => 'other@example.test'], $cookies)
            ->assertOk()->assertJsonPath('email', $user->email)->assertJsonPath('display_name', '担当者');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'is_staff' => false, 'user_timezone' => 'Asia/Tokyo']);
        $this->refreshApplication();
        $this->call('PATCH', '/api/users/me/profile/', $proof + ['notification_view_mode' => 'compact', 'start_of_the_week' => 1,
            'language' => 'en', 'goals' => ['team' => true]], $cookies)->assertOk()->assertJsonPath('user', $user->id);
        $this->refreshApplication();
        $this->call('GET', '/api/users/me/profile/', [], $cookies)->assertOk()->assertJsonPath('notification_view_mode', 'compact')
            ->assertJsonPath('goals.team', true)->assertJsonPath('language', 'en');
        $this->getJson('/api/users/me/profile/')->assertUnauthorized();
        $this->call('GET', '/api/users/me/settings/', [], $cookies)->assertOk()->assertJsonPath('workspace.invites', 0);
        $this->call('GET', '/api/users/me/accounts/', [], $cookies)->assertOk()->assertExactJson([]);
        $this->call('PATCH', '/api/users/me/onboard/', $proof + ['is_onboarded' => true], $cookies)->assertOk();
        $this->assertDatabaseHas('profiles', ['user_id' => $user->id, 'is_onboarded' => true]);
    }
}
