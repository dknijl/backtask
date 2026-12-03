<?php

namespace App\Http;

use App\Mail\AuthMailQueue;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AuthMailController
{
    public function __invoke(Request $request): Response
    {
        $kind = $request->input('kind');
        $data = $request->validate([
            'kind' => ['required', 'in:magic,reset,email-code'],
            'to' => ['required', 'string', 'email:rfc', 'max:255'],
            ...($kind !== 'reset' ? ['code' => ['required', $kind === 'magic' ? 'digits:8' : 'digits:6', 'string']] : [
                'site' => ['required', 'url:http,https', 'max:2048'],
                'uidb64' => ['required', 'regex:/^[A-Za-z0-9_-]{1,128}$/D'],
                'token' => ['required', 'regex:/^[A-Za-z0-9_-]{1,256}$/D'],
            ]),
        ]);
        AuthMailQueue::enqueue($data);
        return response()->noContent(202);
    }
}
