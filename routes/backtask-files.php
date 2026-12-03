<?php

use App\Backtask\ProjectFiles;
use App\Http\Middleware\MemberFormCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/workspaces/{slug}/projects/{project}/shared-files')->whereUuid('project')
    ->middleware(EncryptCookies::class)->controller(ProjectFiles::class)->group(function (): void {
        Route::get('/', 'index');
        Route::get('{item}/content', 'content')->whereUuid('item');
        Route::middleware(MemberFormCsrf::class)->group(function (): void {
            Route::post('/', 'create');
            Route::patch('{item}', 'update')->whereUuid('item');
            Route::delete('{item}', 'delete')->whereUuid('item');
        });
    });
