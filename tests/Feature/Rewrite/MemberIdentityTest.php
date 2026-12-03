<?php

namespace Tests\Feature\Rewrite;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\SessionTestCase;

final class MemberIdentityTest extends SessionTestCase
{
    use \Tests\UsesNativeApplication;

    protected function refreshApplication(): void
    {
        parent::refreshApplication();
        config(['plane.bridge_token' => null]);
        Http::preventStrayRequests();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Schema::table('instances', fn (Blueprint $table) => $table->boolean('is_setup_done')->default(true));
        Schema::table('users', fn (Blueprint $table) => $table->string('last_login_medium')->default('email'));
        Schema::create('instance_configurations', function (Blueprint $table): void {
            $table->string('key');
            $table->text('value')->nullable();
            $table->boolean('is_encrypted')->default(false);
            $table->softDeletes();
        });
    }

    public function test_public_session_lifecycle_is_independent_of_the_admin_and_bridge(): void
    {
        $fields = ['email' => ' ADMIN@EXAMPLE.TEST ', 'password' => 'original-password', 'next_path' => '/settings/profile'];
        $this->http('GET', '/api/users/session/')->assertExactJson(['is_authenticated' => false]);
        $this->http('POST', '/auth/sign-in/', $fields)->assertForbidden();
        $csrf = $this->http('GET', '/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $fields['csrfmiddlewaretoken'] = $csrf->json('csrf_token');
        $this->http('POST', '/auth/sign-in/', $fields, $cookies, ['HTTP_ORIGIN' => 'https://outside.test'])->assertForbidden();
        $this->assertDatabaseCount('laravel_member_sessions', 0);
        $login = $this->http('POST', '/auth/sign-in/', $fields, $cookies)->assertRedirectContains('next_path=%2Fsettings%2Fprofile');
        $cookies['plane_user_session'] = $login->getCookie('plane_user_session', false)->getValue();
        $this->assertDatabaseCount('laravel_member_sessions', 1);
        $session = $this->http('GET', '/api/users/session/', [], $cookies)->assertOk()->assertJsonPath('user.id', self::USER);
        $this->assertArrayNotHasKey('password', $session->json('user'));
        $admin = $this->http('GET', '/api/instances/admins/csrf/')->assertOk();
        $adminCookie = ['plane_admin_session' => $admin->getCookie('plane_admin_session', false)->getValue()];
        $adminLogin = $this->http('POST', '/api/instances/admins/sign-in/', [
            'email' => $fields['email'], 'password' => $fields['password'], '_token' => $admin->json('csrf_token'),
        ], $adminCookie)->assertRedirectContains('general');
        $cookies['plane_admin_session'] = $adminLogin->getCookie('plane_admin_session', false)->getValue();
        $this->http('POST', '/auth/sign-out/', ['csrfmiddlewaretoken' => $fields['csrfmiddlewaretoken']], $cookies)->assertRedirect();
        $this->http('GET', '/api/users/session/', [], $cookies)->assertExactJson(['is_authenticated' => false]);
        $this->assertDatabaseCount('laravel_member_sessions', 0);
        $this->http('GET', '/api/instances/admins/session/', [], $cookies)->assertJsonPath('user.id', self::USER);
        $this->assertNotNull(DB::table('users')->value('last_logout_time'));
        Http::assertNothingSent();
    }

    public function test_offline_operator_reset_replaces_a_django_credential(): void
    {
        $password = 'Unique-zinc-thunder!5997';
        $this->artisan('plane:reset-password', ['email' => 'admin@example.test'])
            ->expectsQuestion('New password', $password)->expectsQuestion('Confirm new password', $password)->assertSuccessful();
        self::assertTrue(\App\Auth\DjangoPassword::matches($password, DB::table('users')->value('password')));
        $this->assertDatabaseHas('users', ['id' => self::USER, 'is_password_autoset' => false]);
        Http::assertNothingSent();
    }

    public function test_disabled_login_and_invalid_password_leave_no_session(): void
    {
        $csrf = $this->http('GET', '/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $fields = ['email' => 'admin@example.test', 'password' => 'wrong', 'csrfmiddlewaretoken' => $csrf->json('csrf_token')];
        $this->http('POST', '/auth/sign-in/', $fields, $cookies)->assertRedirectContains('AUTHENTICATION_FAILED_SIGN_IN');
        DB::table('instance_configurations')->insert(['key' => 'ENABLE_EMAIL_PASSWORD', 'value' => '0']);
        $fields['password'] = 'original-password';
        $this->http('POST', '/auth/sign-in/', $fields, $cookies)->assertRedirectContains('EMAIL_PASSWORD_AUTHENTICATION_DISABLED');
        $this->assertDatabaseCount('laravel_member_sessions', 0);
    }
}
