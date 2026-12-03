<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class MemberFormCsrf
{
    private const COOKIE = 'plane_form_token';

    public function issue(Request $request): JsonResponse
    {
        $token = $request->cookie(self::COOKIE) ?: bin2hex(random_bytes(32));

        return response()->json(['csrf_token' => $token], headers: ['Cache-Control' => 'no-store'])
            ->withCookie(Cookie::create(self::COOKIE, $token, 0, '/', config('session.domain'),
                config('plane.member_cookie_secure'), true, false, Cookie::SAMESITE_LAX))
            // Axios mirrors this host-only cookie into X-XSRF-TOKEN on same-origin requests.
            ->withCookie(Cookie::create('XSRF-TOKEN', $token, 0, '/', null,
                config('plane.member_cookie_secure'), false, false, Cookie::SAMESITE_LAX));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $source = $request->header('Origin');
        if ($source === null && $request->isSecure()) {
            $referer = parse_url($request->header('Referer') ?? '');
            $source = isset($referer['scheme'], $referer['host'])
                ? $referer['scheme'].'://'.$referer['host'].(isset($referer['port']) ? ':'.$referer['port'] : '')
                : '';
        }
        if ($source !== null && $source !== $request->getSchemeAndHttpHost()
            && !in_array($source, config('cors.allowed_origins'), true)) {
            abort(403);
        }
        $token = $request->input('csrfmiddlewaretoken') ?? $request->header('X-CSRFToken') ?? $request->header('X-CSRF-TOKEN') ?? $request->header('X-XSRF-TOKEN');
        $cookie = $request->cookie(self::COOKIE);
        abort_unless(is_string($token) && is_string($cookie) && $cookie !== '' && hash_equals($cookie, $token), 403);

        return $next($request);
    }
}
