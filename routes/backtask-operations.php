<?php

use App\Backtask\CalendarFeed;
use App\Backtask\Operations;
use App\Http\Middleware\MemberFormCsrf;
use App\Http\ProjectScreenController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::get('api/backtask-calendar/{subscription}.ics',[CalendarFeed::class,'download'])->whereUuid('subscription')->middleware('signed')->name('backtask.calendar.feed');
Route::middleware(EncryptCookies::class)->group(function (): void {
    foreach (['backtask-preferences'=>'settings','projects/{project}/text-format'=>'project'] as $path=>$action) {
        Route::get('api/workspaces/{slug}/'.$path,[App\Backtask\WorkspacePreferences::class,$action])->whereUuid('project');
        Route::patch('api/workspaces/{slug}/'.$path,[App\Backtask\WorkspacePreferences::class,$action])->whereUuid('project')->middleware(MemberFormCsrf::class);
    }
    Route::get('api/workspaces/{slug}/projects/{project}/lifecycle-impact',[App\Workspaces\ExternalWorkspaceController::class,'impact'])->whereUuid('project');
    Route::get('{slug}/settings/operations',ProjectScreenController::class)->defaults('screen','backtask-operations');
    Route::get('{slug}/settings/calendar',ProjectScreenController::class)->defaults('screen','backtask-calendar');
    Route::prefix('api/workspaces/{slug}/backtask-operations')->group(function (): void {
        Route::get('announcements',[Operations::class,'announcements']);
        Route::get('policy',[Operations::class,'policy']);
        Route::get('audit',[Operations::class,'audit']);
        Route::get('storage',[Operations::class,'storage']);
        Route::get('calendar',[CalendarFeed::class,'manage']);
        Route::middleware(MemberFormCsrf::class)->group(function (): void {
            Route::post('announcements',[Operations::class,'saveNotice']);
            Route::match(['patch','delete'],'announcements/{notice}',[Operations::class,'saveNotice'])->whereUuid('notice');
            Route::patch('policy',[Operations::class,'policy']);
            Route::match(['post','delete'],'calendar',[CalendarFeed::class,'manage']);
        });
    });
});
