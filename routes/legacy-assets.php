<?php

use App\Assets\AssetController;
use App\Assets\LegacyFileAssets;
use App\Http\Middleware\MemberFormCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function (): void {
    Route::get('api/users/file-assets/{key}',[LegacyFileAssets::class,'metadata'])->name('assets.legacy.user');
    Route::get('api/workspaces/file-assets/{workspace}/{key}',[LegacyFileAssets::class,'metadata'])->whereUuid('workspace')->name('assets.legacy.workspace');
    Route::prefix('api/workspaces/{slug}/projects/{project}/issues/{issue}/issue-attachments')->whereUuid(['project','issue'])->group(function (): void {
        Route::get('/',[AssetController::class,'attachments'])->name('assets.legacy.issue.list');
        Route::post('/',[LegacyFileAssets::class,'create'])->middleware(MemberFormCsrf::class)->name('assets.legacy.issue.create');
        Route::delete('{asset}',[LegacyFileAssets::class,'removeAttachment'])->whereUuid('asset')->middleware(MemberFormCsrf::class);
    });
    Route::middleware(MemberFormCsrf::class)->group(function (): void {
        Route::post('api/assets/v2/workspaces/{slug}/duplicate-assets/{asset}',[LegacyFileAssets::class,'duplicate'])->whereUuid('asset');
        Route::post('api/workspaces/{slug}/file-assets',[LegacyFileAssets::class,'create'])->name('assets.legacy.workspace.create');
        Route::post('api/users/file-assets',[LegacyFileAssets::class,'create'])->name('assets.legacy.user.create');
        Route::delete('api/users/file-assets/{key}',[LegacyFileAssets::class,'metadata'])->name('assets.legacy.user.delete');
        Route::delete('api/workspaces/file-assets/{workspace}/{key}',[LegacyFileAssets::class,'metadata'])->whereUuid('workspace')->name('assets.legacy.workspace.delete');
        Route::post('api/workspaces/file-assets/{workspace}/{key}/restore',[LegacyFileAssets::class,'metadata'])->whereUuid('workspace')->name('assets.legacy.workspace.restore');
    });
});
