<?php

namespace App\Http;

use App\Auth\DjangoPassword;
use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class MemberSessionController
{
    public function password(Request $request): Response
    {
        $id = $request->json('user_id');
        $password = $request->json('password');
        $user = Str::isUuid($id) ? PlaneUser::find($id) : null;
        if (!$user || $user->is_bot || (!$user->is_active && $user->last_logout_time !== null)
            || !is_string($password) || $password === '' || !DjangoPassword::matches($password, $user->getAuthPassword())) {
            return response('', 401);
        }

        return response()->noContent();
    }

    public function login(Request $request, MemberSession $session): JsonResponse
    {
        $id = $request->json('user_id');
        $tag = $request->json('credential_tag');
        if (!Str::isUuid($id) || !is_string($tag)) {
            return response()->json([], 401);
        }
        return DB::transaction(function () use ($id, $tag, $session): JsonResponse {
            $user = PlaneUser::whereKey($id)->sharedLock()->first();
            if (!$user || !$user->is_active || $user->is_bot ||
                !hash_equals($user->bridgeCredentialTag(), $tag)) {
                return response()->json([], 401);
            }
            $claims = $session->issue($user);
            return response()->json($claims)->withCookie($session->cookie($claims['expires_at']));
        });
    }

    public function introspect(MemberSession $session): JsonResponse
    {
        $claims = $session->inspect();
        return $claims === null ? response()->json([], 401) : response()->json($claims);
    }

    public function logout(MemberSession $session): Response
    {
        $session->revoke();
        return response()->noContent();
    }
}
