<?php

use App\Backtask\Teams;
use App\Http\Middleware\MemberFormCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/workspaces/{slug}/backtask-teams')->middleware(EncryptCookies::class)
    ->controller(Teams::class)->group(function (): void {
        Route::get('/', 'index');
        Route::middleware(MemberFormCsrf::class)->group(function (): void {
            Route::post('/', 'save');
            Route::patch('{team}', 'save')->whereUuid('team');
            Route::delete('{team}', 'delete')->whereUuid('team');
        });
    });
