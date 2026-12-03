<?php

use App\Http\Middleware\MemberFormCsrf;
use App\Pages\PageController;
use App\Pages\PageDuplicateController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/workspaces/{slug}/projects/{project}/pages')->whereUuid('project')
    ->middleware(EncryptCookies::class)->controller(PageController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::get('{page}', 'show')->whereUuid('page');
        Route::get('{page}/description', 'description')->whereUuid('page');
        Route::get('{page}/versions/{version?}', 'versions')->whereUuid(['page', 'version']);
        Route::middleware(MemberFormCsrf::class)->group(function (): void {
            Route::post('/', 'create');
            Route::patch('{page}/description', App\Pages\PageDescriptionController::class)->whereUuid('page');
            Route::post('{page}/duplicate', PageDuplicateController::class)->whereUuid('page');
            Route::match(['patch', 'delete'], '{page}', 'change')->whereUuid('page');
            Route::post('{page}/access', 'change')->whereUuid('page')->defaults('action', 'access');
            Route::match(['post', 'delete'], '{page}/{action}', 'change')->whereUuid('page')->whereIn('action', ['lock', 'archive']);
        });
    });

Route::prefix('api/workspaces/{slug}')->middleware(EncryptCookies::class)->controller(\App\Pages\PageEndpoints::class)->group(function ():void {
    Route::get('pages/{page}/live-access','live')->whereUuid('page');
    Route::get('projects/{project}/pages-summary','summary')->whereUuid('project');
    Route::match(['post','delete'],'projects/{project}/favorite-pages/{page}','favorite')->whereUuid(['project','page'])->middleware(MemberFormCsrf::class);
});
