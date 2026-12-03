<?php

use App\Http\Middleware\MemberFormCsrf;
use App\Views\SavedViews;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/workspaces/{slug}')->middleware(EncryptCookies::class)->controller(SavedViews::class)->group(function (): void {
    foreach (['views', 'projects/{project}/views'] as $prefix) {
        Route::prefix($prefix)->whereUuid('project')->group(function (): void {
            Route::get('{view?}', 'read')->whereUuid('view');
            Route::get('{view}/issues', 'items')->whereUuid('view');
            Route::post('/', 'write')->middleware(MemberFormCsrf::class);
            Route::match(['PUT', 'PATCH', 'DELETE'], '{view}', 'write')->whereUuid('view')->middleware(MemberFormCsrf::class);
        });
    }
    Route::get('issues', 'items');
    Route::prefix('projects/{project}/user-favorite-views')->whereUuid('project')->group(function (): void {
        Route::get('/', 'favorite');
        Route::post('/', 'favorite')->middleware(MemberFormCsrf::class);
        Route::delete('{view}', 'favorite')->whereUuid('view')->middleware(MemberFormCsrf::class);
    });
});
