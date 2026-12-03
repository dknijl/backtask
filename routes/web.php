<?php

use App\Http\NativeBrowserController;
use App\Http\TimezonesController;
use App\Pages\PageController;
use App\WorkItems\WorkItemBrowserController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

require __DIR__.'/project-screens.php';
require __DIR__.'/backtask.php';
require __DIR__.'/backtask-library.php';
require __DIR__.'/backtask-wiki.php';
require __DIR__.'/backtask-attributes.php';
require __DIR__.'/backtask-files.php';
require __DIR__.'/backtask-teams.php';

Route::get('/health', static fn () => response()->json(['status' => 'OK']))->name('health');
Route::get('/robots.txt', static fn () => response("User-agent: *\nDisallow: /", 200, ['Content-Type' => 'text/plain']));
Route::get('/api/timezones', TimezonesController::class)->name('timezones');
Route::middleware(EncryptCookies::class)->group(function (): void {
    Route::get('sign-in', static fn (Illuminate\Http\Request $request) => redirect()->route('web.home', $request->query()))->name('web.sign-in');
    foreach (['', config('plane.space_path').'/'] as $surface) {
        Route::get($surface.'accounts/{action}', [NativeBrowserController::class, 'recovery'])
            ->whereIn('action', ['forgot-password', 'reset-password']);
    }
    Route::get('/', [NativeBrowserController::class, 'web'])->name('web.home');
    Route::get('/settings/profile', [NativeBrowserController::class, 'web'])->name('web.profile');
    Route::get('/settings/profile/api-tokens', [NativeBrowserController::class, 'web'])->name('web.api-tokens');
    Route::prefix(config('plane.admin_path'))->group(function (): void {
        Route::get('/', [NativeBrowserController::class, 'admin'])->name('admin.home');
        Route::get('/authentication/{provider}', [NativeBrowserController::class, 'admin'])
            ->whereIn('provider', ['google', 'github', 'gitlab', 'gitea'])
            ->defaults('section', 'authentication')->name('admin.provider');
        Route::get('/workspace/create', [NativeBrowserController::class, 'admin'])
            ->defaults('section', 'workspace/create')->name('admin.create-workspace');
        Route::get('/{section}', [NativeBrowserController::class, 'admin'])
            ->whereIn('section', ['general', 'authentication', 'email', 'ai', 'image', 'workspace'])->name('admin.section');
    });
});
Route::get(config('plane.space_path'), [NativeBrowserController::class, 'space'])
    ->middleware(EncryptCookies::class)->name('space.home');

Route::middleware(EncryptCookies::class)->group(function (): void {
    Route::get('/workspace-invitations', [NativeBrowserController::class, 'web'])->name('web.workspace-invitations');
    Route::get('/create-workspace', [NativeBrowserController::class, 'web'])->name('web.create-workspace');
    $reserved = array_filter(['api', 'auth', 'live', 'internal', 'build', 'storage', 'assets', 'static', 'health',
        'settings', 'accounts', 'sign-up', 'signin', 'login', 'register', 'profile', 'onboarding', config('plane.admin_path'), config('plane.space_path')]);
    $slug = '(?!(?:'.implode('|', array_map(static fn ($name) => preg_quote($name, '/'), $reserved)).')(?:/|$))[a-zA-Z0-9_-]+';
    Route::prefix('{slug}')->where(['slug' => $slug])->group(function (): void {
        Route::get('workspace-views/{builtin}', App\Views\ViewBrowser::class)->whereIn('builtin', ['all-issues','assigned','created','subscribed','notified'])->name('web.default-views');
        Route::get('workspace-views/{view?}', App\Views\ViewBrowser::class)->whereUuid('view')->name('web.workspace-views');
        Route::get('projects/{project}/views/{view?}', App\Views\ViewBrowser::class)->whereUuid(['project', 'view'])->name('web.project-views');
        Route::get('projects/{project}', App\WorkItems\ProjectLanding::class)->whereUuid('project')->name('web.project-landing');
        Route::get('projects/{project}/archives/issues/{issue?}', WorkItemBrowserController::class)->whereUuid(['project', 'issue'])->name('web.archived-issues');
        Route::get('projects/{project}/pages/{page?}', [PageController::class, 'browser'])
            ->whereUuid(['project', 'page'])->name('web.pages');
        Route::get('browse/{identifier}-{sequence}', WorkItemBrowserController::class)
            ->where('identifier', '[^/]+')->where('sequence', '[0-9]{1,10}')->name('web.browse');
        Route::get('projects/{project}/issues', WorkItemBrowserController::class)->whereUuid('project')->name('web.issues');
        Route::get('projects/{project}/issues/{issue}', WorkItemBrowserController::class)
            ->whereUuid(['project', 'issue'])->name('web.issue-redirect');
    });
    Route::prefix('{workspaceSlug}')->where(['workspaceSlug' => $slug])->group(function (): void {
        Route::get('/settings', [NativeBrowserController::class, 'web'])->name('web.workspace-settings');
        Route::get('/settings/exports', [NativeBrowserController::class, 'web'])->name('web.workspace-exports');
        Route::get('/settings/api-tokens', static fn () => redirect()->route('web.api-tokens'));
        Route::get('/', [NativeBrowserController::class, 'web'])->name('web.workspace');
        Route::get('/settings/members', [NativeBrowserController::class, 'web'])->name('web.members');
        Route::get('/projects', [NativeBrowserController::class, 'web'])->name('web.projects');
    });
});

require __DIR__.'/account-ui.php';

Route::get('{unmatched}', static fn () => response()->view('surface', ['surface' => 'web', 'boot' => ['screen' => 'web-not-found', 'locale' => 'ja']], 404))
    ->where('unmatched', '(?!(?:api|auth|live|build|storage|internal|assets|static)(?:/|$)).*')->name('web.not-found');
