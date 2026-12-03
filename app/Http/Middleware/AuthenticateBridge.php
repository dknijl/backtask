<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class AuthenticateBridge
{
    public function handle(Request $request, Closure $next): Response
    {
        $configured = config('plane.bridge_token');
        $token = $request->bearerToken();
        if (!is_string($configured) || $configured === '' || !is_string($token) || !hash_equals($configured, $token)) {
            return response()->json([], 403, ['Cache-Control' => 'no-store']);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
