<?php

use App\Http\Middleware\MemberFormCsrf;
use App\WorkItems\AuthenticateApiKey;
use App\WorkItems\ProjectTaxonomyController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

foreach (['member' => 'api', 'external' => 'api/v1'] as $audience => $prefix) {
    $external = $audience === 'external';
    Route::prefix("$prefix/workspaces/{slug}/projects/{project}")->whereUuid('project')
        ->middleware($external ? AuthenticateApiKey::class : EncryptCookies::class)
        ->name("$audience.taxonomy.")->controller(ProjectTaxonomyController::class)
        ->group(function () use ($external): void {
            foreach (['states' => 'states', 'labels' => $external ? 'labels' : 'issue-labels'] as $kind => $path) {
                Route::get("$path/{record?}", 'read')->whereUuid('record')->defaults('kind', $kind)->name("$kind.read");
                Route::middleware($external ? [] : [MemberFormCsrf::class])->group(function () use ($kind, $path, $external): void {
                    Route::post($path, 'write')->defaults('kind', $kind)->name("$kind.create");
                    Route::match(!$external && $kind === 'labels' ? ['PATCH', 'PUT', 'DELETE'] : ['PATCH', 'DELETE'],
                        "$path/{record}", 'write')->whereUuid('record')->defaults('kind', $kind)->name("$kind.change");
                });
            }
            if (!$external) {
                Route::get('intake-state', 'read')->defaults('kind', 'states')->name('intake');
                Route::post('states/{record}/mark-default', 'write')->whereUuid('record')->defaults('kind', 'states')
                    ->middleware(MemberFormCsrf::class)->name('default');
                Route::post('bulk-create-labels', 'write')->defaults('kind', 'labels')
                    ->middleware(MemberFormCsrf::class)->name('bulk');
            }
        });
}
Route::get('{slug}/settings/projects/{project}/{kind}', [ProjectTaxonomyController::class, 'browser'])
    ->whereUuid('project')->whereIn('kind', ['states', 'labels'])->middleware(EncryptCookies::class)->name('web.project-taxonomy');
