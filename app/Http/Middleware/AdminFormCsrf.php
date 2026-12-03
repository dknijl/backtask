<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

final class AdminFormCsrf extends PreventRequestForgery
{
    // The Svelte and legacy admin pages obtain a token from the JSON endpoint.
    protected $addHttpCookie = false;

    protected function getTokenFromRequest($request)
    {
        return parent::getTokenFromRequest($request) ?: $request->input('csrfmiddlewaretoken') ?: $request->header('X-CSRFToken');
    }
}
