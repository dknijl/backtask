<?php

use App\Backtask\WorkspaceMode;
use App\Http\Middleware\MemberFormCsrf;
use App\Http\ProjectScreenController;
use App\WorkItems\WorkItemBrowserController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function (): void {
    Route::get('api/workspaces/{slug}/backtask-mode', WorkspaceMode::class);
    Route::get('api/workspaces/{slug}/projects/{project}/milestones/{milestone}/burndown', \App\Backtask\MilestoneBurndown::class)->whereUuid(['project','milestone']);
    Route::get('api/workspaces/{slug}/projects/{project}/backtask-summary', \App\Backtask\ProjectSummary::class)->whereUuid('project');
    Route::prefix('api/workspaces/{slug}/projects/{project}/issue-actions')->whereUuid(['project','issue'])->group(function ():void{
        Route::get('trash',[\App\Backtask\IssueRecovery::class,'handle']);
        Route::middleware(MemberFormCsrf::class)->group(function ():void{
            Route::post('{issue}/restore',[\App\Backtask\IssueRecovery::class,'handle']);
            Route::post('{issue}/duplicate',[\App\Backtask\IssueTransfer::class,'duplicate']);
            Route::post('{issue}/move-preview',[\App\Backtask\IssueTransfer::class,'move'])->name('backtask.move-preview');
            Route::post('{issue}/move',[\App\Backtask\IssueTransfer::class,'move']);
        });
    });
    Route::prefix('api/workspaces/{slug}/projects/{project}/issue-batches')->whereUuid('project')->group(function ():void{
        Route::post('/', [\App\Backtask\IssueBatch::class,'preview'])->middleware(MemberFormCsrf::class);
        Route::get('{batch}', [\App\Backtask\IssueBatch::class,'show'])->whereUuid('batch');
        Route::post('{batch}/apply', [\App\Backtask\IssueBatch::class,'apply'])->whereUuid('batch')->middleware(MemberFormCsrf::class);
    });
    Route::prefix('api/workspaces/{slug}/projects/{project}/backtask-chart')->whereUuid('project')->group(function (): void {
        Route::patch('{issue}/order', [\App\Backtask\IssueChart::class,'order'])->whereUuid('issue')->middleware(MemberFormCsrf::class);
        Route::patch('{issue}', [\App\Backtask\IssueChart::class,'edit'])->whereUuid('issue')->middleware(MemberFormCsrf::class);
        Route::get('export/{format}', [\App\Backtask\IssueChart::class,'download'])->whereIn('format',['csv','xlsx','print']);
    });
    Route::patch('api/workspaces/{slug}/backtask-mode', WorkspaceMode::class)->middleware(MemberFormCsrf::class);
    Route::get('{slug}/settings/teams', ProjectScreenController::class)->defaults('screen','backtask-teams');
    Route::prefix('{slug}/projects/{project}')->whereUuid('project')->group(function (): void {
        foreach (['board', 'gantt'] as $layout) {
            Route::get($layout, WorkItemBrowserController::class)->defaults('backtaskLayout',$layout === 'board' ? 'kanban' : 'gantt');
        }
        Route::get('home', ProjectScreenController::class)->defaults('screen','backtask-home');
        Route::get('files', ProjectScreenController::class)->defaults('screen','backtask-files');
        Route::get('wiki/{wikiId?}', ProjectScreenController::class)->whereUuid('wikiId')->defaults('screen','backtask-wiki');
    });
});

require __DIR__.'/backtask-operations.php';

require __DIR__.'/backtask-integrations.php';
