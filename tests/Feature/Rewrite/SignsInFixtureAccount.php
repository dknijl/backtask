<?php

namespace Tests\Feature\Rewrite;

trait SignsInFixtureAccount
{
    private function loginFixtureAccount(string $email): array
    {
        $this->refreshApplication();
        $csrf = $this->getJson('/auth/get-csrf-token/')->assertOk();
        $cookies = ['plane_form_token' => $csrf->getCookie('plane_form_token', false)->getValue()];
        $token = $csrf->json('csrf_token');
        $login = $this->call('POST', '/auth/sign-in/', ['csrfmiddlewaretoken' => $token,
            'email' => $email, 'password' => 'synthetic-fixture-password'], $cookies);
        $cookies['plane_user_session'] = $login->getCookie('plane_user_session', false)->getValue();
        return [$cookies, $token];
    }
}
