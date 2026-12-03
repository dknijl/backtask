<?php

use App\Assets\AssetController;
use App\Http\Middleware\MemberFormCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/assets/v2')->controller(AssetController::class)->group(function (): void {
    Route::post('uploads/{asset}', 'upload')->whereUuid('asset')->middleware('signed')->name('assets.upload');
    Route::get('static/{asset}', 'read')->whereUuid('asset')->name('assets.static');
    Route::middleware(EncryptCookies::class)->group(function (): void {
        Route::get('workspaces/{slug}/{asset}', 'read')->whereUuid('asset')->name('assets.workspace.read');
        Route::get('workspaces/{slug}/download/{asset}', 'read')->whereUuid('asset')->name('assets.workspace.download');
        Route::get('workspaces/{slug}/check/{asset}', 'check')->whereUuid('asset')->name('assets.workspace.check');
        Route::middleware(MemberFormCsrf::class)->group(function (): void {
            Route::post('workspaces/{slug}', 'create')->name('assets.workspace.create');
            Route::match(['patch', 'delete'], 'workspaces/{slug}/{asset}', 'update')->whereUuid('asset')->name('assets.workspace.update');
            Route::post('workspaces/{slug}/restore/{asset}', 'restore')->whereUuid('asset')->name('assets.workspace.restore');
            Route::post('user-assets', 'create')->name('assets.user.create');
            Route::match(['patch', 'delete'], 'user-assets/{asset}', 'update')->whereUuid('asset')->name('assets.user.update');
        });
        Route::prefix('workspaces/{slug}/projects/{project}')->whereUuid('project')->group(function (): void {
            Route::get('{asset}', 'read')->whereUuid('asset')->name('assets.project.read');
            Route::get('download/{asset}', 'read')->whereUuid('asset')->name('assets.project.download');
            Route::prefix('issues/{issue}/attachments')->whereUuid('issue')->group(function (): void {
                Route::get('/', 'attachments')->name('assets.attachments.list');
                Route::get('{asset}', 'read')->whereUuid('asset')->name('assets.attachments.read');
                Route::middleware(MemberFormCsrf::class)->group(function (): void {
                    Route::post('/', 'create')->name('assets.attachments.create');
                    Route::match(['patch', 'delete'], '{asset}', 'update')->whereUuid('asset')->name('assets.attachments.update');
                });
            });
            Route::middleware(MemberFormCsrf::class)->group(function (): void {
                Route::post('/', 'create')->name('assets.project.create');
                Route::post('{entity}/bulk', 'bindProjectAssets')->whereUuid('entity')->name('assets.project.bind');
                Route::match(['patch', 'delete'], '{asset}', 'update')->whereUuid('asset')->name('assets.project.update');
            });
        });
    });
});

require __DIR__.'/legacy-assets.php';
require __DIR__.'/external-assets.php';
