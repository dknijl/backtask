<?php

use App\Assets\AssetController;
use App\Assets\ExternalAssetRead;
use App\WorkItems\AuthenticateApiKey;
use Illuminate\Support\Facades\Route;

Route::get('api/assets/v2/content/{keyId}/{asset}',[ExternalAssetRead::class,'content'])
    ->whereUuid(['keyId','asset'])->middleware('signed:relative')->name('assets.api.content');
Route::prefix('api/v1')->middleware(AuthenticateApiKey::class)->name('external.')->group(function (): void {
    foreach ([''=>'user','/server'=>'server'] as $suffix=>$variant) {
        Route::post('assets/user-assets'.$suffix,[AssetController::class,'create'])->name('assets.user.'.$variant.'.create');
        Route::match(['patch','delete'],'assets/user-assets/{asset}'.$suffix,[AssetController::class,'update'])->whereUuid('asset')->name('assets.user.'.$variant.'.update');
    }
    Route::prefix('workspaces/{slug}')->group(function (): void {
        Route::post('assets',[AssetController::class,'create'])->name('assets.generic.create');
        Route::get('assets/{asset}',[ExternalAssetRead::class,'show'])->whereUuid('asset')->name('assets.generic.read');
        Route::patch('assets/{asset}',[AssetController::class,'update'])->whereUuid('asset')->name('assets.generic.update');
        foreach (['issues/{issue}/issue-attachments'=>'issue','work-items/{issue}/attachments'=>'work-item'] as $path=>$alias) {
            Route::prefix('projects/{project}/'.$path)->whereUuid(['project','issue'])->name('assets.'.$alias.'.')->group(function (): void {
                Route::get('/',[AssetController::class,'attachments'])->name('list');
                Route::post('/',[AssetController::class,'create'])->name('create');
                Route::get('{asset}',[ExternalAssetRead::class,'show'])->whereUuid('asset')->name('read');
                Route::match(['patch','delete'],'{asset}',[AssetController::class,'update'])->whereUuid('asset')->name('update');
            });
        }
    });
});
