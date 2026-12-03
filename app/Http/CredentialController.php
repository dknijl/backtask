<?php

namespace App\Http;

use App\Auth\DjangoPassword;
use App\Auth\MemberSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class CredentialController
{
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
}
