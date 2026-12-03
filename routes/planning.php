<?php

use App\Http\Middleware\MemberFormCsrf;
use App\Planning\PlanningController;
use App\Planning\PlanningIssues;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/workspaces/{slug}/projects/{project}')->whereUuid('project')->middleware(EncryptCookies::class)
    ->group(function (): void {
        foreach (['cycles' => 'cycle-issues', 'modules' => 'issues'] as $kind => $relation) {
            Route::get($kind.'/{group?}', [PlanningController::class, 'read'])->whereUuid('group')->defaults('kind', $kind);
            Route::get('archived-'.$kind.'/{group?}', [PlanningController::class, 'read'])->whereUuid('group')->defaults('kind', $kind)
                ->name('planning.archived.'.$kind);
            Route::get($kind.'/{group}/'.$relation.'/{issue?}', [PlanningIssues::class, 'read'])
                ->whereUuid(['group', 'issue'])->defaults('kind', $kind);
            Route::middleware(MemberFormCsrf::class)->group(function () use ($kind, $relation) {
                Route::post($kind, [PlanningController::class, 'write'])->defaults('kind', $kind);
                Route::match(['PUT', 'PATCH', 'DELETE'], $kind.'/{group}', [PlanningController::class, 'write'])
                    ->whereUuid('group')->defaults('kind', $kind);
                Route::match(['POST', 'DELETE'], $kind.'/{group}/archive', [PlanningController::class, 'archive'])
                    ->whereUuid('group')->defaults('kind', $kind);
                Route::post($kind.'/{group}/'.$relation, [PlanningIssues::class, 'assign'])->whereUuid('group')->defaults('kind', $kind);
                Route::delete($kind.'/{group}/'.$relation.'/{issue}', [PlanningIssues::class, 'assign'])
                    ->whereUuid(['group', 'issue'])->defaults('kind', $kind);
            });
        }
        Route::post('issues/{issue}/modules', [PlanningIssues::class, 'modulesForIssue'])->whereUuid('issue')
            ->defaults('kind', 'modules')->middleware(MemberFormCsrf::class);
    });

Route::prefix('api/v1/workspaces/{slug}/projects/{project}')->whereUuid('project')->name('external.planning.')
    ->middleware(App\WorkItems\AuthenticateApiKey::class)->group(function () {
        foreach (['cycles' => 'cycle-issues', 'modules' => 'module-issues'] as $kind => $relation) {
            Route::get($kind.'/{group?}', [PlanningController::class, 'read'])->whereUuid('group')->defaults('kind', $kind)->name($kind.'.read');
            Route::get($kind.'-lite', [PlanningController::class, 'read'])->defaults('kind', $kind)->name($kind.'.lite');
            Route::get('archived-'.$kind, [PlanningController::class, 'read'])->defaults('kind', $kind)->name('archived.'.$kind);
            Route::post($kind, [PlanningController::class, 'write'])->defaults('kind', $kind)->name($kind.'.create');
            Route::match(['PATCH', 'DELETE'], $kind.'/{group}', [PlanningController::class, 'write'])
                ->whereUuid('group')->defaults('kind', $kind)->name($kind.'.change');
            Route::post($kind.'/{group}/archive', [PlanningController::class, 'archive'])->whereUuid('group')->defaults('kind', $kind)->name($kind.'.archive');
            Route::delete('archived-'.$kind.'/{group}/unarchive', [PlanningController::class, 'archive'])
                ->whereUuid('group')->defaults('kind', $kind)->name($kind.'.restore');
            Route::get($kind.'/{group}/'.$relation, [PlanningIssues::class, 'read'])->whereUuid('group')->defaults('kind', $kind)->name($kind.'.issues');
            Route::post($kind.'/{group}/'.$relation, [PlanningIssues::class, 'assign'])->whereUuid('group')->defaults('kind', $kind)->name($kind.'.assign');
            Route::delete($kind.'/{group}/'.$relation.'/{issue}', [PlanningIssues::class, 'assign'])
                ->whereUuid(['group', 'issue'])->defaults('kind', $kind)->name($kind.'.unassign');
        }
    });

Route::prefix('api/workspaces/{slug}')->middleware(EncryptCookies::class)->controller(App\Planning\PlanningPreferences::class)
    ->group(function () {
        foreach (['cycles', 'modules'] as $kind) {
            Route::get($kind, 'workspace')->defaults('kind', $kind);
            Route::prefix('projects/{project}')->whereUuid('project')->group(function () use ($kind) {
                Route::get($kind.'/{group}/user-properties', 'properties')->whereUuid('group')->defaults('kind', $kind);
                Route::get('user-favorite-'.$kind, 'favorite')->defaults('kind', $kind);
                Route::middleware(MemberFormCsrf::class)->group(function () use ($kind) {
                    Route::patch($kind.'/{group}/user-properties', 'properties')->whereUuid('group')->defaults('kind', $kind);
                    Route::post('user-favorite-'.$kind, 'favorite')->defaults('kind', $kind);
                    Route::delete('user-favorite-'.$kind.'/{group}', 'favorite')->whereUuid('group')->defaults('kind', $kind);
                });
            });
        }
        Route::post('projects/{project}/cycles/date-check', 'dates')->whereUuid('project')->defaults('kind', 'cycles')->middleware(MemberFormCsrf::class);
    });

Route::prefix('api/workspaces/{slug}/projects/{project}/cycles/{group}')->whereUuid(['project', 'group'])
    ->middleware(EncryptCookies::class)->group(function () {
        Route::get('progress', [App\Planning\CycleProgress::class, 'show'])->defaults('kind', 'cycles');
        Route::get('analytics', [App\Planning\CycleProgress::class, 'show'])->defaults('kind', 'cycles');
        Route::post('transfer-issues', [PlanningIssues::class, 'transfer'])->defaults('kind', 'cycles')->middleware(MemberFormCsrf::class);
    });
Route::post('api/v1/workspaces/{slug}/projects/{project}/cycles/{group}/transfer-issues', [PlanningIssues::class, 'transfer'])
    ->whereUuid(['project', 'group'])->defaults('kind', 'cycles')->middleware(App\WorkItems\AuthenticateApiKey::class)
    ->name('external.planning.cycles.transfer');

Route::prefix('api/workspaces/{slug}/projects/{project}/modules/{group}/module-links')->whereUuid(['project', 'group'])
    ->middleware(EncryptCookies::class)->group(function () {
        Route::get('{link?}', [App\Planning\ModuleLinks::class, 'handle'])->whereUuid('link')->defaults('kind', 'modules');
        Route::post('/', [App\Planning\ModuleLinks::class, 'handle'])->defaults('kind', 'modules')->middleware(MemberFormCsrf::class);
        Route::match(['PUT', 'PATCH', 'DELETE'], '{link}', [App\Planning\ModuleLinks::class, 'handle'])
            ->whereUuid('link')->defaults('kind', 'modules')->middleware(MemberFormCsrf::class);
    });

Route::get('{slug}/projects/{project}/{kind}/{group?}', App\Planning\PlanningBrowserController::class)
    ->whereUuid(['project', 'group'])->whereIn('kind', ['cycles', 'modules'])->middleware(EncryptCookies::class)->name('web.planning');
