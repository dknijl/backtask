<?php

use App\Backtask\ProjectHooks;
use App\Backtask\ProjectMailboxes;
use App\Http\Middleware\MemberFormCsrf;
use App\Http\ProjectScreenController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function (): void {
    Route::get('{slug}/settings/projects/{project}/integrations',ProjectScreenController::class)->whereUuid('project')->defaults('screen','backtask-integrations');
    Route::prefix('api/workspaces/{slug}/projects/{project}/backtask-integrations')->whereUuid('project')->group(function (): void {
        foreach (['webhooks'=>ProjectHooks::class,'mailboxes'=>ProjectMailboxes::class] as $path=>$controller) {
            Route::get($path,[$controller,'index']);
            Route::get($path.'/{id}/history',[$controller,'history'])->whereUuid('id');
            Route::middleware(MemberFormCsrf::class)->group(function () use ($path,$controller): void {
                Route::post($path,[$controller,'save']);
                Route::match(['patch','delete'],$path.'/{id}',[$controller,'save'])->whereUuid('id');
            });
        }
        Route::post('mailboxes/{id}/rotate',[ProjectMailboxes::class,'rotate'])->whereUuid('id')->middleware(MemberFormCsrf::class);
        Route::post('webhooks/{id}/test',[ProjectHooks::class,'test'])->whereUuid('id')->middleware(MemberFormCsrf::class);
    });
});
