<?php

use App\Http\ProjectController;
use App\Http\ProjectScreenController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->prefix('{slug}')->group(function (): void {
    Route::get('settings/projects', ProjectScreenController::class)->defaults('screen', 'settings-projects');
    Route::get('settings/billing', ProjectScreenController::class)->defaults('screen', 'billing');
    Route::get('settings/webhooks/{hook?}', ProjectScreenController::class)->whereUuid('hook')->defaults('screen', 'webhooks');
    Route::get('projects/archives', ProjectScreenController::class)->defaults('screen', 'project-archives');
    Route::prefix('settings/projects/{project}')->whereUuid('project')->group(function (): void {
        Route::get('/', ProjectScreenController::class)->defaults('screen', 'project-settings');
        Route::get('features/{section}', ProjectScreenController::class)->whereIn('section', ['cycles','modules','views','pages','intake'])->defaults('screen', 'project-feature');
        Route::get('estimates', ProjectScreenController::class)->defaults('screen', 'estimates');
        Route::get('automations', ProjectScreenController::class)->defaults('screen', 'automations');
    });
    Route::prefix('projects/{project}')->whereUuid('project')->group(function (): void {
        Route::get('intake', ProjectScreenController::class)->defaults('screen', 'intake');
        Route::get('archives/{section}', ProjectScreenController::class)->whereIn('section', ['cycles','modules'])->defaults('screen', 'group-archives');
        Route::get('settings/{remaining?}', static function (Request $request, string $slug, string $project, ?string $remaining = null) {
            return redirect('/'.rawurlencode($slug).'/settings/projects/'.$project.'/'.($remaining ? trim($remaining, '/').'/' : '').($request->getQueryString() ? '?'.$request->getQueryString() : ''));
        })->where('remaining', '.*');
        Route::get('inbox', static fn (string $slug, string $project) => redirect('/'.rawurlencode($slug).'/projects/'.$project.'/intake/'));
    });

});
Route::get('api/workspaces/{slug}/projects/details', [ProjectController::class, 'index'])->middleware(EncryptCookies::class);

Route::delete('api/workspaces/{slug}/projects/{project}', [App\Workspaces\ExternalWorkspaceController::class, 'lifecycle'])
    ->whereUuid('project')->middleware([EncryptCookies::class, App\Http\Middleware\MemberFormCsrf::class])->name('web.projects.delete');

Route::match(['POST','DELETE'], 'api/workspaces/{slug}/projects/{project}/archive', [App\Workspaces\ExternalWorkspaceController::class, 'lifecycle'])
    ->whereUuid('project')->middleware([EncryptCookies::class, App\Http\Middleware\MemberFormCsrf::class])->name('web.projects.archive');

Route::prefix('api/workspaces/{slug}/projects/{project}')->whereUuid('project')->middleware(EncryptCookies::class)->group(function (): void {
    Route::post('estimates/{estimate}/estimate-points',[App\Http\EstimateController::class,'point'])->whereUuid('estimate')->middleware(App\Http\Middleware\MemberFormCsrf::class);
    Route::match(['patch','delete'],'estimates/{estimate}/estimate-points/{point}',[App\Http\EstimateController::class,'point'])->whereUuid(['estimate','point'])->middleware(App\Http\Middleware\MemberFormCsrf::class);
    Route::get('project-estimates', App\Http\EstimateController::class)->name('web.active-estimate');
    Route::get('estimates/{estimate?}', App\Http\EstimateController::class)->whereUuid('estimate');
    Route::post('estimates', App\Http\EstimateController::class)->middleware(App\Http\Middleware\MemberFormCsrf::class);
    Route::match(['PATCH','DELETE'], 'estimates/{estimate}', App\Http\EstimateController::class)->whereUuid('estimate')->middleware(App\Http\Middleware\MemberFormCsrf::class);
});
Route::prefix('api/workspaces/{slug}/webhooks')->middleware(EncryptCookies::class)->group(function (): void {
    Route::get('{hook?}', App\Http\WorkspaceWebhooksController::class)->whereUuid('hook');
    Route::get('{hook}/logs', App\Http\WorkspaceWebhooksController::class)->whereUuid('hook')->name('web.webhook-logs');
    Route::middleware(App\Http\Middleware\MemberFormCsrf::class)->group(function (): void {
        Route::post('/', App\Http\WorkspaceWebhooksController::class);
        Route::match(['PATCH','DELETE'], '{hook}', App\Http\WorkspaceWebhooksController::class)->whereUuid('hook');
        Route::post('{hook}/regenerate', App\Http\WorkspaceWebhooksController::class)->whereUuid('hook')->name('web.webhook-secret');
    });
});
Route::prefix('api/workspaces/{slug}/projects/{project}')->whereUuid('project')->middleware(EncryptCookies::class)->group(function (): void {
    Route::get('inbox-issues/{entry?}', App\Http\IntakeController::class)->whereUuid('entry');
    Route::post('inbox-issues', App\Http\IntakeController::class)->middleware(App\Http\Middleware\MemberFormCsrf::class);
    Route::match(['PATCH','DELETE'], 'inbox-issues/{entry}', App\Http\IntakeController::class)->whereUuid('entry')->middleware(App\Http\Middleware\MemberFormCsrf::class);
    Route::get('intakes', App\Http\IntakeDefinitions::class)->name('web.intake-info');
    Route::get('intake-issues/{entry?}', App\Http\IntakeController::class)->whereUuid('entry');
    Route::post('intake-issues', App\Http\IntakeController::class)->middleware(App\Http\Middleware\MemberFormCsrf::class);
    Route::match(['PATCH','DELETE'], 'intake-issues/{entry}', App\Http\IntakeController::class)->whereUuid('entry')->middleware(App\Http\Middleware\MemberFormCsrf::class);
});
Route::get('api/workspaces/{slug}/webhook-logs/{hook}', App\Http\WorkspaceWebhooksController::class)->whereUuid('hook')->middleware(EncryptCookies::class)->name('web.webhook-history');
Route::middleware(EncryptCookies::class)->group(function (): void {
    foreach (['GET','POST'] as $method) {
        $guard = $method === 'POST' ? [App\Http\Middleware\MemberFormCsrf::class] : [];
        Route::match([$method], 'api/users/me/workspaces/invitations', [App\Http\PersonalInvitationsController::class,'workspaces'])->middleware($guard);
        Route::match([$method], 'api/workspaces/{slug}/projects/{project}/join/{invite}', [App\Http\PersonalInvitationsController::class,'project'])
            ->whereUuid(['project','invite'])->middleware($guard);
    }
    Route::get('invitations', [App\Http\NativeBrowserController::class,'web'])->name('web.invitations');
    Route::get('project-invitations', [App\Http\NativeBrowserController::class,'web'])->name('web.project-invitations');
});

Route::get('api/workspaces/{slug}/entity-search', [App\Http\WorkspaceSearchController::class, 'suggestions'])->middleware(EncryptCookies::class);
Route::get('api/workspaces/{slug}/projects/{project}/search-issues', [App\Http\WorkspaceSearchController::class, 'issuePicker'])->whereUuid('project')->middleware(EncryptCookies::class);
Route::get('api/workspaces/{slug}/search', App\Http\WorkspaceSearchController::class)->middleware(EncryptCookies::class);
