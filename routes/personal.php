<?php

use App\Http\Middleware\MemberFormCsrf;
use App\Personal\WorkspaceBootstrap;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function () {
    foreach (['dashboard','activity-graph','issues-completed-graph'] as $kind) {
        Route::get('api/users/me/workspaces/{slug}/'.$kind, App\Personal\UserDashboard::class)->defaults('kind',$kind);
    }
    Route::get('api/users/me/workspaces/{slug}/project-roles', [WorkspaceBootstrap::class, 'roles']);
    Route::prefix('api/workspaces/{slug}')->controller(WorkspaceBootstrap::class)->group(function () {
        Route::get('workspace-members/me', 'member');
        Route::get('states', 'states');
        foreach (['sidebar-preferences' => 'sidebar', 'user-properties' => 'properties'] as $path => $name) {
            Route::get($path, 'preferences')->name('personal.'.$name);
            Route::patch($path, 'preferences')->middleware(MemberFormCsrf::class)->name('personal.'.$name.'.write');
        }
    });
});
Route::prefix('api/workspaces/{slug}')->middleware(EncryptCookies::class)->group(function () {
    foreach (['estimates', 'labels'] as $kind) {
        Route::get($kind, [App\Personal\HomeWidgets::class, 'scopedList'])->defaults('kind', $kind);
    }
    Route::get('home-preferences/{key?}', [App\Personal\HomeWidgets::class,'preferences']);
    Route::patch('home-preferences/{key}', [App\Personal\HomeWidgets::class,'preferences'])->middleware(MemberFormCsrf::class);
    foreach (['stickies' => App\Personal\Stickies::class, 'draft-issues' => App\Personal\Drafts::class] as $kind => $controller) {
        Route::get($kind.'/{record?}', $controller)->whereUuid('record');
        Route::post($kind, $controller)->middleware(MemberFormCsrf::class);
        Route::match(['PATCH','DELETE'], $kind.'/{record}', $controller)->whereUuid('record')->middleware(MemberFormCsrf::class);
    }
    Route::post('draft-to-issue/{record}', App\Personal\Drafts::class)->whereUuid('record')->middleware(MemberFormCsrf::class)->name('personal.publish');
    Route::prefix('users/notifications')->group(function () {
        Route::get('{kind}', App\Personal\Inbox::class)->whereIn('kind',['unread']);
        Route::post('{kind}', App\Personal\Inbox::class)->whereIn('kind',['mark-all-read'])->middleware(MemberFormCsrf::class);
        Route::get('{record?}', App\Personal\Inbox::class)->whereUuid('record');
        Route::match(['PATCH','DELETE'],'{record}', App\Personal\Inbox::class)->whereUuid('record')->middleware(MemberFormCsrf::class);
        Route::match(['POST','DELETE'],'{record}/{kind}', App\Personal\Inbox::class)->whereUuid('record')->whereIn('kind',['archive','read'])->middleware(MemberFormCsrf::class);
    });
});
Route::prefix('api/workspaces/{slug}')->middleware(EncryptCookies::class)->group(function () {
    Route::get('{kind}/{person}', [App\Personal\Insights::class,'profile'])->whereUuid('person')
        ->whereIn('kind',['user-profile','user-stats','user-issues','user-activity']);
    foreach (['advance-analytics','advance-analytics-stats','advance-analytics-charts'] as $kind) {
        Route::get('projects/{project}/'.$kind, App\Personal\ProjectAnalytics::class)->whereUuid('project')->defaults('kind',$kind);
    }
    foreach (['advance-analytics', 'project-stats', 'advance-analytics-charts', 'advance-analytics-stats'] as $kind) {
        Route::get($kind, App\Personal\WorkspaceAnalytics::class)->defaults('kind', $kind);
    }
});
Route::prefix('{slug}')->middleware(EncryptCookies::class)->where(['slug' => '(?!(?:api|auth|live|internal|settings|accounts|god-mode|spaces)(?:/|$))[a-zA-Z0-9_-]+'])
    ->group(function () {
        Route::get('{screen}', App\Personal\PersonalBrowser::class)->whereIn('screen',['stickies','drafts','notifications','active-cycles'])->name('web.personal');
        Route::get('analytics', fn (string $slug) => redirect('/'.rawurlencode($slug).'/analytics/overview/'));
        Route::get('analytics/{section}', App\Personal\PersonalBrowser::class)->defaults('screen','analytics')->whereIn('section',['overview','work-items'])->name('web.analytics');
        Route::get('profile/{person}/{section?}', App\Personal\PersonalBrowser::class)->defaults('screen','user-profile')->whereUuid('person')
            ->whereIn('section',['assigned','created','subscribed','activity'])->name('web.user-profile');
    });
Route::prefix('api/workspaces/{slug}')->middleware(EncryptCookies::class)->group(function () {
    Route::get('recent-visits', [App\Personal\QuickLinks::class,'recent']);
    Route::get('quick-links/{record?}', App\Personal\QuickLinks::class)->whereUuid('record');
    Route::post('quick-links', App\Personal\QuickLinks::class)->middleware(MemberFormCsrf::class);
    Route::match(['PATCH','DELETE'],'quick-links/{record}', App\Personal\QuickLinks::class)->whereUuid('record')->middleware(MemberFormCsrf::class);
});

Route::prefix('api/workspaces/{slug}/user-favorites')->middleware(EncryptCookies::class)->controller(App\Personal\Favorites::class)->group(function () {
    Route::get('/', 'index');
    Route::get('{favorite}/group', 'index')->whereUuid('favorite');
    Route::post('/', 'write')->middleware(MemberFormCsrf::class);
    Route::match(['PATCH','DELETE'], '{favorite}', 'write')->whereUuid('favorite')->middleware(MemberFormCsrf::class);
});

Route::prefix('api/workspaces/{slug}')->middleware(EncryptCookies::class)->controller(App\Personal\AnalyticReports::class)->group(function(){
    Route::get('analytics','report');
    Route::get('default-analytics','report')->name('analysis.overview');
    Route::get('analytic-view/{report?}','views')->whereUuid('report');
    Route::get('saved-analytic-view/{report}','report')->whereUuid('report');
    Route::middleware(MemberFormCsrf::class)->group(function(){
        Route::post('export-analytics','report');
        Route::post('analytic-view','views');
        Route::match(['PATCH','DELETE'],'analytic-view/{report}','views')->whereUuid('report');
    });
});

Route::get('api/users/me/activities',[App\Personal\ActivityReports::class,'mine'])->middleware(EncryptCookies::class);
Route::post('api/workspaces/{slug}/user-activity/{person}/export',[App\Personal\ActivityReports::class,'download'])
    ->whereUuid('person')->middleware([EncryptCookies::class,MemberFormCsrf::class]);
