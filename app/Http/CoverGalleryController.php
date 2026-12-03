<?php

namespace App\Http;

use App\Auth\MemberSession;
use App\Instance\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

final class CoverGalleryController
{
    public function __invoke(Request $request, MemberSession $session): JsonResponse
    {
        abort_unless($session->user(), 401);
        $key = Settings::read(['UNSPLASH_ACCESS_KEY' => config('instance.flags.UNSPLASH_ACCESS_KEY')])['UNSPLASH_ACCESS_KEY'];
        if (!$key) {
            return response()->json([]);
        }

        $options = $request->validate([
            'query' => ['sometimes', 'nullable', 'string', 'max:255'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,30'],
        ]);
        $params = ['page' => $options['page'] ?? 1, 'per_page' => $options['per_page'] ?? 20];
        $path = 'photos';
        if (($options['query'] ?? '') !== '') {
            $params['query'] = $options['query'];
            $path = 'search/photos';
        }

        try {
            $photos = Http::acceptJson()->withToken($key, 'Client-ID')->withoutRedirecting()->timeout(8)
                ->get('https://api.unsplash.com/'.$path, $params);
        } catch (ConnectionException) {
            return response()->json(['errors' => ['Unsplash is unavailable.']], 502);
        }
        return response()->json($photos->json() ?? ['errors' => ['Unsplash is unavailable.']], $photos->status());
    }
}
