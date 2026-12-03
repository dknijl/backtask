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

final class CredentialController
{
    // The trusted bootstrap caller inserts this verifier in the transaction that creates
    // the user/profile/instance role. This endpoint cannot alter an existing account.
    public function provision(Request $request): JsonResponse
    {
        $password = $request->json('password');
        if (!is_string($password) || $password === '') {
            return response()->json([], 422);
        }
        return response()->json(['encoded' => DjangoPassword::encode($password)]);
    }

    public function change(Request $request, MemberSession $session): JsonResponse
    {
        $password = $request->json('new_password');
        $old = $request->json('old_password');
        $initialOnly = $request->routeIs('member.password.set');
        if (!is_string($password) || $password === '') {
            return response()->json(['error_message' => 'INVALID_PASSWORD'], 422);
        }
        return $this->changeFor($session, $password, $old, $initialOnly);
    }

    public function changeFor(MemberSession $session, #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] mixed $old, bool $initialOnly): JsonResponse
    {
        return DB::transaction(function () use ($session, $password, $old, $initialOnly): JsonResponse {
            // The session supplies the target. User IDs in the request body have no effect.
            $user = $session->lockedUser();
            if ($user === null) {
                return response()->json([], 401);
            }
            if (!$user->is_password_autoset) {
                if ($initialOnly) {
                    return response()->json(['error_message' => 'PASSWORD_ALREADY_SET'], 422);
                }
                if (!is_string($old) || !DjangoPassword::matches($old, $user->getAuthPassword())) {
                    return response()->json(['error_message' => 'INCORRECT_OLD_PASSWORD'], 422);
                }
            }
            $user->forceFill(['password' => DjangoPassword::encode($password), 'is_password_autoset' => false])->save();
            $claims = $session->issue($user);
            return response()->json($claims)->withCookie($session->cookie($claims['expires_at']));
        });
    }

    public function operatorReset(Request $request): Response
    {
        $id = $request->json('user_id');
        $tag = $request->json('credential_tag');
        $password = $request->json('password');
        if (!Str::isUuid($id) || !is_string($tag) || !is_string($password) || $password === '') {
            return response('', 401);
        }
        return DB::transaction(function () use ($id, $tag, $password): Response {
            $user = PlaneUser::whereKey($id)->lockForUpdate()->first();
            if (!$user || $user->is_bot || !hash_equals($user->bridgeCredentialTag(), $tag)) {
                return response('', 401);
            }
            if ($user->is_password_autoset || !DjangoPassword::matches($password, $user->getAuthPassword())) {
                $user->forceFill(['password' => DjangoPassword::encode($password), 'is_password_autoset' => false])->save();
            }
            return response()->noContent();
        });
    }
}
