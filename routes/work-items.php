<?php

use App\Http\Middleware\MemberFormCsrf;
use App\WorkItems\AuthenticateApiKey;
use App\WorkItems\IssueLifecycle;
use App\WorkItems\WorkItemController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

foreach (['member' => 'api', 'external' => 'api/v1'] as $audience => $prefix) {
    $external = $audience === 'external';
    Route::prefix("$prefix/workspaces/{slug}")->middleware($external ? AuthenticateApiKey::class : EncryptCookies::class)
        ->name("$audience.")->controller(WorkItemController::class)->group(function () use ($external): void {
            foreach ($external ? ['issues', 'work-items'] : ['issues'] as $alias) {
                Route::prefix("projects/{project}/$alias")->whereUuid('project')->name("$alias.")->group(function () use ($external): void {
                    Route::get('/', 'index')->name('index');
                    Route::get('/{issue}', 'show')->whereUuid('issue')->name('show');
                    Route::get('/{issue}/comments/{comment?}', [App\WorkItems\IssueComments::class, 'read'])->whereUuid(['issue', 'comment'])->name('comments.read');
                    if ($external) {
                        Route::get('/{issue}/links/{link?}', [App\WorkItems\IssueLinks::class, 'handle'])->whereUuid(['issue','link'])->name('links.read');
                        Route::post('/{issue}/links', [App\WorkItems\IssueLinks::class, 'handle'])->whereUuid('issue')->name('links.create');
                        Route::match(['PATCH','DELETE'], '/{issue}/links/{link}', [App\WorkItems\IssueLinks::class, 'handle'])->whereUuid(['issue','link'])->name('links.change');
                    }
                    Route::middleware($external ? [] : [MemberFormCsrf::class])->group(function (): void {
                        Route::post('/{issue}/comments', [App\WorkItems\IssueComments::class, 'write'])->whereUuid('issue')->name('comments.create');
                        Route::match(['PATCH', 'DELETE'], '/{issue}/comments/{comment}', [App\WorkItems\IssueComments::class, 'write'])->whereUuid(['issue', 'comment'])->name('comments.change');
                        Route::post('/', 'save')->name('create');
                        Route::patch('/{issue}', 'save')->whereUuid('issue')->name('update');
                        Route::delete('/{issue}', [IssueLifecycle::class, 'delete'])->whereUuid('issue')->name('delete');
                    });
                });
            }
            if ($external) {
                Route::get('projects/{project}/work-items/{issue}/relations', [App\WorkItems\IssueDetails::class, 'relations'])->whereUuid(['project','issue'])->name('relations.read');
                Route::post('projects/{project}/work-items/{issue}/relations', [App\WorkItems\IssueDetails::class, 'addRelations'])->whereUuid(['project','issue'])->name('relations.create');
            }
            if (!$external) {
                Route::prefix('projects/{project}/issues/{issue}')->whereUuid(['project', 'issue'])->controller(App\WorkItems\IssueDiscussion::class)
                    ->group(function (): void {
                        Route::get('history', 'history');
                        Route::get('meta', [App\WorkItems\IssueDetails::class, 'meta']);
                        Route::get('sub-issues', [App\WorkItems\IssueDetails::class, 'children']);
                        Route::get('issue-relation', [App\WorkItems\IssueDetails::class, 'relations']);
                        Route::get('issue-links/{link?}', [App\WorkItems\IssueLinks::class, 'handle'])->whereUuid('link');
                        Route::middleware(MemberFormCsrf::class)->group(function () {
                            Route::post('sub-issues', [App\WorkItems\IssueDetails::class, 'assignChildren']);
                            Route::post('issue-relation', [App\WorkItems\IssueDetails::class, 'addRelations']);
                            Route::post('remove-relation', [App\WorkItems\IssueDetails::class, 'removeRelation']);
                            Route::post('issue-links', [App\WorkItems\IssueLinks::class, 'handle']);
                            Route::match(['PATCH', 'PUT', 'DELETE'], 'issue-links/{link}', [App\WorkItems\IssueLinks::class, 'handle'])->whereUuid('link');
                        });
                        Route::get('issue-subscribers', 'subscribers');
                        Route::post('issue-subscribers', 'subscribers')->middleware(MemberFormCsrf::class);
                        Route::delete('issue-subscribers/{subscriber}', 'subscribers')->whereUuid('subscriber')->middleware(MemberFormCsrf::class);
                        Route::get('subscribe', 'subscribe');
                        Route::match(['POST', 'DELETE'], 'subscribe', 'subscribe')->middleware(MemberFormCsrf::class);
                    });
                Route::get('projects/{project}/intake-work-items/{issue}/description-versions/{version?}', [App\WorkItems\IssueVersions::class, 'read'])
                    ->whereUuid(['project', 'issue', 'version'])->name('intake.versions');
                foreach (['issue', 'comment'] as $parent) {
                    $path = 'projects/{project}/'.$parent.'s/{'.$parent.'}/reactions';
                    Route::get($path, App\WorkItems\IssueReactions::class)->whereUuid(['project', $parent]);
                    Route::post($path, App\WorkItems\IssueReactions::class)->whereUuid(['project', $parent])->middleware(MemberFormCsrf::class);
                    Route::delete($path.'/{code}', App\WorkItems\IssueReactions::class)->whereUuid(['project', $parent])->middleware(MemberFormCsrf::class);
                }
                Route::get('projects/{project}/work-items/{issue}/description-versions/{version?}', [App\WorkItems\IssueVersions::class, 'read'])
                    ->whereUuid(['project', 'issue', 'version']);
                Route::get('projects/{project}/project-members/me', [App\WorkItems\IssueDisplayPreferences::class, 'membership'])->whereUuid('project');
                Route::get('projects/{project}/user-properties', [App\WorkItems\IssueDisplayPreferences::class, 'preferences'])->whereUuid('project');
                Route::patch('projects/{project}/user-properties', [App\WorkItems\IssueDisplayPreferences::class, 'preferences'])
                    ->whereUuid('project')->middleware(MemberFormCsrf::class);
                Route::prefix('projects/{project}')->whereUuid('project')->controller(IssueLifecycle::class)->group(function (): void {
                    Route::get('archived-issues', 'archived');
                    Route::get('deleted-issues', 'removed');
                    Route::get('issues/{issue}/archive', 'archived')->whereUuid('issue');
                    Route::middleware(MemberFormCsrf::class)->group(function (): void {
                        Route::match(['POST', 'DELETE'], 'issues/{issue}/archive', 'archive')->whereUuid('issue');
                        Route::post('bulk-archive-issues', 'archive');
                        Route::delete('bulk-delete-issues', 'delete');
                    });
                });
            }
            Route::get('work-items/{identifier}-{sequence}', 'show')->where('identifier', '[^/]+')->whereNumber('sequence')->name('identifier');
        });
}
