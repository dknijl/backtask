<?php

namespace App\Auth;

use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Cookie;

final class MemberSession
{
    public const COOKIE = 'plane_user_session';
    private readonly Store $store;
    private readonly SessionGuard $guard;
    private bool $hasCookie;

    public function __construct(Request $request)
    {
        // A dedicated store keeps member lifetimes and garbage collection separate from Admin.
        $lifetime = (int) ceil(config('plane.member_session_age') / 60);
        $handler = new DatabaseSessionHandler(DB::connection(), 'laravel_member_sessions', $lifetime);
        $this->store = new Store(self::COOKIE, $handler, serialization: 'json');
        $cookie = $request->cookie(self::COOKIE);
        $this->hasCookie = is_string($cookie) && $this->store->isValidId($cookie);
        if ($this->hasCookie) {
            $this->store->setId($cookie);
        }
        $this->guard = new SessionGuard(
            'member', Auth::createUserProvider('plane'), $this->store, hashKey: app('encrypter')->getKey(),
        );
    }

    public function issue(PlaneUser $user): array
    {
        // SessionGuard::login destroys the supplied old session ID and regenerates the token.
        $this->guard->login($user);
        $expiresAt = now()->timestamp + config('plane.member_session_age');
        $this->store->put('member_expires_at', $expiresAt);
        $this->store->save();
        if (random_int(1, 100) <= 2) {
            $this->store->getHandler()->gc(config('plane.member_session_age'));
        }

        return $this->claims($user, $expiresAt);
    }

    public function cookie(int $expiresAt): Cookie
    {
        return Cookie::create(self::COOKIE, $this->store->getId(), $expiresAt, '/',
            config('session.domain'), config('plane.member_cookie_secure'), true, false, Cookie::SAMESITE_LAX);
    }

    public function inspect(): ?array
    {
        $user = $this->verifiedUser(false);
        return $user === null ? null : $this->claims($user, $this->store->get('member_expires_at'));
    }

    public function user(): ?PlaneUser
    {
        return $this->verifiedUser(false);
    }

    public function lockedUser(): ?PlaneUser
    {
        return $this->verifiedUser(true);
    }

    private function verifiedUser(bool $lock): ?PlaneUser
    {
        if (!$this->hasCookie) {
            return null;
        }
        $this->store->start();
        $tag = $this->store->get('password_hash_member');
        $expiresAt = $this->store->get('member_expires_at');
        if (!is_string($tag) || !is_int($expiresAt) || $expiresAt <= now()->timestamp) {
            return null;
        }
        $id = $this->store->get($this->guard->getName());
        $query = PlaneUser::whereKey($id);
        $user = $lock ? $query->lockForUpdate()->first() : $query->first();
        if ($lock && !DB::table('laravel_member_sessions')->where('id', $this->store->getId())->lockForUpdate()->first(['id'])) {
            return null;
        }
        if (!$user || !$user->is_active || $user->is_bot ||
            !hash_equals($this->guard->hashPasswordForCookie($user->getAuthPassword()), $tag)) {
            return null;
        }

        return $user;
    }

    public function revoke(): void
    {
        if ($this->hasCookie) {
            $this->store->getHandler()->destroy($this->store->getId());
        }
    }

    private function claims(PlaneUser $user, int $expiresAt): array
    {
        return ['user_id' => $user->getKey(), 'audience' => 'member', 'expires_at' => $expiresAt];
    }
}
