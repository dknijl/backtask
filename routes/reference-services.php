<?php

use App\Http\WorkspaceSearchController;
use App\Personal\Stickies;
use App\WorkItems\AuthenticateApiKey;
use App\WorkItems\IssueDiscussion;
use App\WorkItems\WorkItemController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1/workspaces/{slug}')->middleware(AuthenticateApiKey::class)->name('external.services.')->group(function () {
    Route::prefix('projects/{project}/intake-issues')->whereUuid('project')->group(function () {
        Route::match(['GET','POST'],'/', App\Http\IntakeController::class)->name('intake.collection');
        Route::match(['GET','PATCH','DELETE'],'{entry}', App\Http\IntakeController::class)->whereUuid('entry')->name('intake.detail');
    });
    foreach (['issues','work-items'] as $alias) {
        Route::get($alias.'/search', [WorkspaceSearchController::class,'externalIssues'])->name($alias.'.search');
        Route::get('projects/{project}/'.$alias.'/{issue}/activities/{activity?}', [IssueDiscussion::class,'externalActivities'])
            ->whereUuid(['project','issue','activity'])->name($alias.'.activities');
    }
    Route::get('issues/{identifier}-{sequence}', [WorkItemController::class,'show'])
        ->where('identifier','[^/]+')->whereNumber('sequence')->name('issues.by-identifier');
    foreach (['', '.json'] as $suffix) {
        Route::match(['GET','POST'], 'stickies'.$suffix, Stickies::class)->name('stickies.collection'.$suffix);
        Route::match(['GET','PATCH','PUT','DELETE'], 'stickies/{record}'.$suffix, Stickies::class)
            ->whereUuid('record')->name('stickies.detail'.$suffix);
    }
});

Route::prefix('api/workspaces/{slug}')->middleware(\Illuminate\Cookie\Middleware\EncryptCookies::class)->group(function () {
    Route::get('project-members', [App\Personal\MemberViewSettings::class,'roster']);
    Route::get('projects/{project}/preferences/member/{member}', [App\Personal\MemberViewSettings::class,'project'])->whereUuid(['member','project']);
    Route::get('workspace-themes/{id?}', App\Workspaces\WorkspaceThemes::class)->whereUuid('id');
    Route::middleware(App\Http\Middleware\MemberFormCsrf::class)->group(function () {
        Route::post('workspace-views', [App\Personal\MemberViewSettings::class,'workspace']);
        Route::post('projects/{project}/project-views', [App\Personal\MemberViewSettings::class,'project'])->whereUuid('project');
        Route::patch('projects/{project}/preferences/member/{member}', [App\Personal\MemberViewSettings::class,'project'])->whereUuid(['member','project']);
        Route::post('workspace-themes', App\Workspaces\WorkspaceThemes::class);
        Route::match(['PATCH','DELETE'],'workspace-themes/{id}', App\Workspaces\WorkspaceThemes::class)->whereUuid('id');
    });
});

Route::prefix('api/workspaces/{slug}/projects/{project}')->whereUuid('project')->middleware(\Illuminate\Cookie\Middleware\EncryptCookies::class)
    ->group(function () {
        Route::get('issues/list',[App\WorkItems\ProjectIssueOperations::class,'selected']);
        Route::post('issue-dates',[App\WorkItems\ProjectIssueOperations::class,'dates'])->middleware(App\Http\Middleware\MemberFormCsrf::class);
        Route::get('issues/{issue}/versions/{version?}', App\WorkItems\IssueSnapshots::class)->whereUuid(['issue','version']);
        foreach (['issues-detail','v2/issues'] as $path) {
            Route::get($path,[WorkItemController::class,'index']);
        }
    });

Route::prefix('api/workspaces/{slug}/projects/{project}')->whereUuid('project')->middleware(\Illuminate\Cookie\Middleware\EncryptCookies::class)->group(function () {
    Route::get('inboxes', App\Http\IntakeDefinitions::class);
    Route::get('invitations/{invite?}', App\Http\ProjectInvitations::class)->whereUuid('invite');
    Route::middleware(App\Http\Middleware\MemberFormCsrf::class)->group(function () {
        foreach (['intakes','inboxes'] as $path) {
            Route::post($path, App\Http\IntakeDefinitions::class);
            Route::delete($path.'/{id}', App\Http\IntakeDefinitions::class)->whereUuid('id');
        }
        Route::post('invitations', App\Http\ProjectInvitations::class);
        Route::delete('invitations/{invite}', App\Http\ProjectInvitations::class)->whereUuid('invite');
    });
});

Route::get('api/v1/workspaces/{slug}/projects/{project}/cycles/{group}/cycle-issues/{issue}',[App\Planning\PlanningIssues::class,'cycleLink'])
    ->whereUuid(['project','group','issue'])->defaults('kind','cycles')->middleware(AuthenticateApiKey::class)->name('external.planning.cycle-link');
Route::middleware(\Illuminate\Cookie\Middleware\EncryptCookies::class)->group(function () {
    Route::get('api/users/last-visited-workspace',[App\Workspaces\ProjectDiscovery::class,'last']);
    Route::get('api/workspaces/{slug}/project-identifiers',[App\Workspaces\ProjectDiscovery::class,'identifiers']);
    Route::middleware(App\Http\Middleware\MemberFormCsrf::class)->group(function () {
        Route::delete('api/workspaces/{slug}/project-identifiers',[App\Workspaces\ProjectDiscovery::class,'identifiers']);
        Route::post('api/workspaces/{slug}/user-favorite-projects',[App\Personal\Favorites::class,'legacyProject']);
        Route::delete('api/workspaces/{slug}/user-favorite-projects/{project}',[App\Personal\Favorites::class,'legacyProject'])->whereUuid('project');
    });
});
