<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

final class AdminFormCsrf extends PreventRequestForgery
{
    // The admin page obtains a token from the JSON endpoint.
    protected $addHttpCookie = false;

    protected function getTokenFromRequest($request)
    {
        return parent::getTokenFromRequest($request) ?: $request->input('csrfmiddlewaretoken') ?: $request->header('X-CSRFToken');
    }
}
