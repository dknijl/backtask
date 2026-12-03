<?php

use App\Http\AdminSessionController;
use App\Http\InstanceConfigurationController;
use App\Http\NativeInstanceController;
use App\Http\Middleware\AdminFormCsrf;
use App\Http\Middleware\MemberFormCsrf;
use App\Http\NativeMemberController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function (): void {
    Route::get('auth/get-csrf-token', [MemberFormCsrf::class, 'issue']);
    Route::get('api/users/session', [NativeMemberController::class, 'session']);
    Route::get('api/users/me', [NativeMemberController::class, 'me']);
    foreach (['auth', 'auth/spaces'] as $prefix) {
        Route::prefix($prefix)->controller(App\Http\NativeOAuthController::class)->group(function (): void {
            Route::get('{provider}', 'handle')->whereIn('provider', ['google', 'github', 'gitlab', 'gitea']);
            Route::get('{provider}/callback', 'handle')->whereIn('provider', ['google', 'github', 'gitlab', 'gitea']);
        });
        Route::prefix($prefix)->middleware(MemberFormCsrf::class)->group(function (): void {
            Route::post('forgot-password', [App\Http\NativePasswordRecoveryController::class, 'forgot']);
            Route::post('reset-password/{uidb64}/{token}', [App\Http\NativePasswordRecoveryController::class, 'reset']);
            Route::post('magic-generate', [App\Http\NativeMagicController::class, 'issue']);
            Route::post('magic-sign-in', [App\Http\NativeMagicController::class, 'redeem']);
            Route::post('magic-sign-up', [App\Http\NativeMagicController::class, 'redeem']);
            Route::post('email-check', [NativeMemberController::class, 'emailCheck']);
            Route::post('sign-in', [NativeMemberController::class, 'password']);
            Route::post('sign-up', [NativeMemberController::class, 'password']);
            Route::post('sign-out', [NativeMemberController::class, 'signOut']);
        });
    }
});
Route::get('api/instances', [NativeInstanceController::class, 'show']);
Route::prefix('api/instances/admins')->middleware([EncryptCookies::class, StartSession::class, AdminFormCsrf::class])
    ->group(function (): void {
        Route::get('/', [NativeInstanceController::class, 'admins']);
        Route::post('/', [NativeInstanceController::class,'changeAdmin'])->block();
        Route::delete('{id}', [NativeInstanceController::class,'changeAdmin'])->whereUuid('id')->block();
        Route::get('csrf', [AdminSessionController::class, 'csrf'])->block();
        Route::post('sign-in', [AdminSessionController::class, 'signIn'])->block();
        Route::post('sign-out', [AdminSessionController::class, 'signOut'])->block();
        Route::post('sign-up-screen-visited', [NativeInstanceController::class, 'visited']);
        Route::post('sign-up', [NativeInstanceController::class, 'setup'])->block();
        Route::get('session', [NativeInstanceController::class, 'session']);
        Route::get('me', [NativeInstanceController::class, 'me']);
    });

Route::prefix('api/instances')->middleware([EncryptCookies::class, StartSession::class, AdminFormCsrf::class])
    ->controller(InstanceConfigurationController::class)->group(function (): void {
        Route::get('configurations', 'list');
        Route::patch('configurations', 'update')->block();
        Route::delete('configurations/disable-email-feature', 'disableEmail')->block();
        Route::post('email-credentials-check', 'testEmail')->block();
    });

Route::patch('api/instances', [NativeInstanceController::class, 'rename'])
    ->middleware([EncryptCookies::class, StartSession::class, AdminFormCsrf::class])->block();

Route::middleware(EncryptCookies::class)->controller(App\Http\WorkspaceController::class)->group(function (): void {
    Route::get('api/users/me/workspaces', 'index');
    Route::get('api/workspaces', 'index');
    Route::post('api/workspaces', 'store')->middleware(MemberFormCsrf::class);
    Route::get('api/workspace-slug-check', 'memberAvailable');
    Route::get('api/workspaces/{slug}', 'settings');
    Route::match(['patch','put'],'api/workspaces/{slug}', 'settings')->middleware(MemberFormCsrf::class);
    Route::delete('api/workspaces/{slug}', 'destroy')->middleware(MemberFormCsrf::class);
});
Route::prefix('api/instances')->middleware([EncryptCookies::class, StartSession::class, AdminFormCsrf::class])
    ->controller(App\Http\WorkspaceController::class)->group(function (): void {
        Route::get('workspace-slug-check', 'available');
        Route::get('workspaces', 'adminIndex');
        Route::post('workspaces', 'adminStore')->block();
    });

Route::prefix('api/workspaces/{slug}/projects')->middleware(EncryptCookies::class)
    ->controller(App\Http\ProjectController::class)->group(function (): void {
        Route::get('/', 'index');
        Route::post('/', 'store')->middleware(MemberFormCsrf::class);
        Route::get('{project}', 'settings')->whereUuid('project');
        Route::patch('{project}', 'settings')->whereUuid('project')->middleware(MemberFormCsrf::class);
    });

Route::post('api/users/me/workspaces/{slug}/projects/invitations', [App\Http\ProjectController::class, 'join'])
    ->middleware([EncryptCookies::class, MemberFormCsrf::class]);

Route::prefix('api/workspaces/{slug}/invitations')->middleware(EncryptCookies::class)
    ->controller(App\Http\WorkspaceInvitationController::class)->group(function (): void {
        Route::get('/', 'pending');
        Route::get('{id}', 'external')->whereUuid('id');
        Route::patch('{id}', 'external')->whereUuid('id')->middleware(MemberFormCsrf::class);
        Route::delete('{id}', 'pending')->whereUuid('id')->middleware(MemberFormCsrf::class);
        Route::post('/', 'invite')->middleware(MemberFormCsrf::class);
        Route::get('{id}/join', 'show')->whereUuid('id');
        Route::post('{id}/join', 'respond')->whereUuid('id')->middleware(MemberFormCsrf::class);
    });

Route::prefix('api/workspaces/{slug}/members')->middleware(EncryptCookies::class)
    ->controller(App\Http\WorkspaceMemberController::class)->group(function (): void {
        Route::get('{id?}', 'index')->whereUuid('id');
        Route::post('/', 'add')->middleware(MemberFormCsrf::class);
        Route::post('leave', 'leave')->middleware(MemberFormCsrf::class);
        Route::match(['PATCH', 'DELETE'], '{id}', 'change')->whereUuid('id')->middleware(MemberFormCsrf::class);
    });

Route::middleware([EncryptCookies::class, MemberFormCsrf::class])->controller(App\Http\NativeAccountSecurityController::class)
    ->group(function (): void {
        Route::post('auth/change-password', 'password');
        Route::post('auth/set-password', 'password');
        Route::post('api/users/me/email/generate-code', 'email');
        Route::patch('api/users/me/email', 'email');
    });

Route::prefix('api/users/me')->middleware(EncryptCookies::class)->controller(App\Http\MemberProfileController::class)
    ->group(function (): void {
        Route::get('settings', 'settings');
        Route::get('profile', 'profile');
        Route::get('accounts/{id?}', 'accounts')->whereUuid('id');
        Route::get('instance-admin', 'adminFlag');
        Route::middleware(MemberFormCsrf::class)->group(function (): void {
            Route::patch('/', 'update');
            Route::patch('profile', 'profile');
            Route::delete('accounts/{id}', 'accounts')->whereUuid('id');
            Route::patch('onboard', 'milestone');
            Route::patch('tour-completed', 'milestone');
        });
    });

require __DIR__.'/planning.php';
require __DIR__.'/views.php';
require __DIR__.'/exports.php';

Route::prefix('api/workspaces/{slug}/projects/{project}')->whereUuid('project')->middleware(EncryptCookies::class)
    ->controller(App\Http\ProjectMemberController::class)->group(function () {
        Route::get('members/{id?}', 'read')->whereUuid('id');
        Route::middleware(MemberFormCsrf::class)->group(function () {
            Route::post('members', 'add');
            Route::match(['PATCH', 'DELETE'], 'members/{id}', 'change')->whereUuid('id');
            Route::post('members/leave', 'change');
        });
    });
Route::get('{slug}/settings/projects/{project}/members', [App\Http\ProjectMemberController::class, 'browser'])
    ->whereUuid('project')->middleware(EncryptCookies::class)->name('web.project-members');

require __DIR__.'/project-taxonomy.php';

Route::prefix('api/users/api-tokens')->middleware(EncryptCookies::class)->controller(App\Auth\PersonalTokens::class)
    ->group(function (): void {
        Route::get('{token?}', 'read')->whereUuid('token');
        Route::post('/', 'write')->middleware(MemberFormCsrf::class);
        Route::match(['PATCH', 'DELETE'], '{token}', 'write')->whereUuid('token')->middleware(MemberFormCsrf::class);
    });

require __DIR__.'/external-projects.php';

require __DIR__.'/personal.php';

require __DIR__.'/reference-services.php';

Route::prefix('api/workspaces/{slug}')->middleware([\Illuminate\Cookie\Middleware\EncryptCookies::class, \App\Http\Middleware\MemberFormCsrf::class])
    ->group(function (): void {
        Route::post('ai-assistant', \App\Instance\WritingAssistant::class);
        Route::post('projects/{project}/ai-assistant', \App\Instance\WritingAssistant::class)->whereUuid('project');
    });
