<?php

use App\Backtask\WorkspaceLibrary;
use App\Http\ProjectScreenController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function ():void {
    Route::get('api/workspaces/{slug}/backtask-library/{section}', WorkspaceLibrary::class)->whereIn('section', WorkspaceLibrary::SECTIONS);
    Route::put('api/workspaces/{slug}/backtask-library/watching/{issue}/note', [WorkspaceLibrary::class,'note'])
        ->whereUuid('issue')->middleware(\App\Http\Middleware\MemberFormCsrf::class);
    Route::get('{slug}/backtask/{section}', ProjectScreenController::class)
        ->whereIn('section', WorkspaceLibrary::SECTIONS)->defaults('screen','backtask-library');
});
