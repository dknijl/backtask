<?php

namespace Tests\Feature\Rewrite;

use App\Auth\CreateAccount;
use App\Auth\MemberSession;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

trait InteractsWithProjectMembers
{
    private function actor(string $email): array
    {
        $user = DB::transaction(fn () => CreateAccount::withPassword($email, '!test', 'Test', '', ''));
        $session = new MemberSession(Request::create('/'));
        $claims = $session->issue($user);
        $cookies = ['plane_user_session' => $session->cookie($claims['expires_at'])->getValue(), 'plane_form_token' => bin2hex(random_bytes(32))];
        $token = $cookies['plane_form_token'];
        $encrypter = app('encrypter');
        foreach ($cookies as $name => $value) {
            $cookies[$name] = $encrypter->encrypt(CookieValuePrefix::create($name, $encrypter->getKey()).$value, false);
        }
        return [$user->id, $cookies, $token];
    }

    private function requestAs(array $actor, string $method, string $path, array $input = []): TestResponse
    {
        $this->app?->flush();
        gc_collect_cycles();
        $this->refreshApplication();
        return $this->call($method, $path, $input, $actor[1], [], ['HTTP_X_CSRFTOKEN' => $actor[2], 'HTTP_ACCEPT' => str_starts_with($path, '/api/') ? 'application/json' : 'text/html']);
    }
}
