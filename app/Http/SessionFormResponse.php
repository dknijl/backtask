<?php

namespace App\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

final class SessionFormResponse
{
    public static function success(string $destination): JsonResponse|RedirectResponse
    {
        if (request()->ajax()) {
            return response()->json(['redirect' => $destination], headers: ['Cache-Control' => 'no-store']);
        }
        return redirect()->away($destination);
    }

    public static function error(string $destination, int $code, string $message, array $context = []): JsonResponse|RedirectResponse
    {
        $error = ['error_code' => $code, 'error_message' => $message];
        if (request()->ajax()) {
            return response()->json($error, $code === 5900 ? 429 : 422, ['Cache-Control' => 'no-store']);
        }
        return redirect()->away($destination.'?'.http_build_query($error + $context));
    }
}
