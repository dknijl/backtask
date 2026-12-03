<?php

namespace App\Http;

use App\Auth\OAuthFailure;
use App\Auth\OAuthProvider;
use App\Auth\OAuthFlow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OAuthController
{
    private function provider(Request $request): OAuthProvider
    {
        $name = $request->input('provider');
        $redirect = $request->input('redirect_uri');
        if (!is_string($name) || !is_string($redirect)) {
            throw new OAuthFailure('OAUTH_NOT_CONFIGURED');
        }
        return new OAuthProvider($name, $request->array('config'), $redirect);
    }

    public function start(Request $request): JsonResponse
    {
        try {
            $provider = $this->provider($request);
            $surface = $request->input('surface');
            $path = $request->input('next_path', '');
            if (!in_array($surface, ['app', 'space'], true) || !is_string($path) || strlen($path) > 4096) {
                throw $provider->failure();
            }
            return response()->json(OAuthFlow::start($provider, $surface, $path));
        } catch (OAuthFailure $failure) {
            return response()->json(['error' => $failure->getMessage()], 422);
        }
    }

    public function callback(Request $request): JsonResponse
    {
        $destination = [];
        try {
            $provider = $this->provider($request);
            $state = $request->input('state');
            $binding = $request->input('binding');
            $flow = OAuthFlow::consume($provider, $state, $binding, (string) $request->input('surface'));
            $destination = ['surface' => $flow->surface, 'next_path' => $flow->next_path];
            return response()->json($destination + OAuthFlow::exchange($provider, $request->input('code'), $state, $binding));
        } catch (OAuthFailure $failure) {
            return response()->json($destination + ['error' => $failure->getMessage()], 422);
        }
    }
}
