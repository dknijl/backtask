<?php

use App\Space\PublicBoardController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::get('api/public/assets/v2/anchor/{anchor}/{asset}', App\Space\PublicAssetController::class)
    ->whereUuid('asset')->middleware(EncryptCookies::class)->name('space.asset');
Route::prefix('api/public/assets/v2/anchor/{anchor}')->middleware([EncryptCookies::class, App\Http\Middleware\MemberFormCsrf::class])
    ->group(function (): void {
        Route::post('/', [App\Assets\AssetController::class, 'create'])->name('space.assets.create');
        Route::match(['patch','delete'], '{asset}', [App\Assets\AssetController::class, 'update'])->whereUuid('asset')->name('space.assets.update');
        Route::post('restore/{asset}', [App\Space\PublicCommentImages::class,'restore'])->whereUuid('asset');
        Route::post('{comment}/bulk', [App\Space\PublicCommentImages::class,'bulk'])->whereUuid('comment');
    });
Route::prefix('api/public/anchor/{anchor}')->controller(PublicBoardController::class)->group(function (): void {
    Route::get('meta', 'metadata');
    Route::get('settings', 'settings');
    Route::get('members', 'members');
    Route::get('issues', 'issues');
    Route::get('issues/{issue}', 'issue')->whereUuid('issue');
    Route::get('{property}', 'properties')->whereIn('property', ['states', 'labels', 'cycles', 'modules']);
});
Route::get('api/public/workspaces/{slug}/projects/{project}/anchor', [PublicBoardController::class, 'lookup'])
    ->whereUuid('project')->middleware(EncryptCookies::class);
Route::prefix(config('plane.space_path'))->group(function (): void {
    Route::get('issues/{anchor}', [PublicBoardController::class, 'page'])->where('anchor', '[a-zA-Z0-9_-]+')->name('space.board');
    Route::get('{slug}/{project}', [PublicBoardController::class, 'lookup'])
        ->whereUuid('project')->middleware(EncryptCookies::class)->name('space.legacy');
});

Route::prefix('api/workspaces/{slug}/projects/{project}/project-deploy-boards')->whereUuid('project')
    ->middleware(EncryptCookies::class)->controller(App\Space\BoardManagementController::class)->group(function (): void {
        Route::get('/', 'show');
        Route::get('{board}', 'show')->whereUuid('board');
        Route::middleware(App\Http\Middleware\MemberFormCsrf::class)->group(function (): void {
            Route::post('/', 'write');
            Route::match(['patch', 'delete'], '{board}', 'write')->whereUuid('board');
        });
    });

Route::prefix('api/public/anchor/{anchor}')->controller(App\Space\BoardFeedbackController::class)
    ->middleware(EncryptCookies::class)->group(function (): void {
        Route::get('issues/{issue}/votes', 'read')->whereUuid('issue')->name('space.votes.read');
        Route::match(['post', 'delete'], 'issues/{issue}/votes', 'write')->whereUuid('issue')
            ->middleware(App\Http\Middleware\MemberFormCsrf::class)->name('space.votes.write');
        foreach (['issue', 'comment'] as $parent) {
            $path = $parent.'s/{'.$parent.'}/reactions';
            Route::get($path, 'read')->whereUuid($parent);
            Route::post($path, 'write')->whereUuid($parent)->middleware(App\Http\Middleware\MemberFormCsrf::class);
            Route::delete($path.'/{code}', 'write')->whereUuid($parent)->middleware(App\Http\Middleware\MemberFormCsrf::class);
        }
    });

Route::prefix('api/public/anchor/{anchor}/issues/{issue}/comments')->whereUuid('issue')
    ->middleware(EncryptCookies::class)->name('space.comments.')->controller(App\WorkItems\IssueComments::class)
    ->group(function (): void {
        Route::get('{comment?}', 'read')->whereUuid('comment')->name('read');
        Route::middleware(App\Http\Middleware\MemberFormCsrf::class)->group(function (): void {
            Route::post('/', 'write')->name('create');
            Route::match(['PATCH', 'DELETE'], '{comment}', 'write')->whereUuid('comment')->name('change');
        });
    });

Route::prefix('api/public/anchor/{anchor}/intakes/{intake}')->whereUuid('intake')
    ->middleware(EncryptCookies::class)
    ->controller(App\Space\PublicIntakeController::class)->group(function (): void {
        foreach (['intake-issues', 'inbox-issues'] as $collection) {
            Route::get($collection, 'read');
            Route::post($collection, 'write')->middleware(App\Http\Middleware\MemberFormCsrf::class);
        }
        Route::get('intake-issues/{entry}', 'read')->whereUuid('entry');
        Route::match(['PATCH', 'DELETE'], 'intake-issues/{entry}', 'write')->whereUuid('entry')->middleware(App\Http\Middleware\MemberFormCsrf::class);
    });
