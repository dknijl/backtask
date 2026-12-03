<?php

use App\Http\AdminSessionController;
use App\Http\InboxStateController;
use App\Http\CredentialController;
use App\Http\AuthMailController;
use App\Http\EmailChangeController;
use App\Http\Middleware\AdminFormCsrf;
use App\Http\MagicCodeController;
use App\Http\MemberSessionController;
use App\Http\PasswordRecoveryController;
use App\Http\OAuthController;
use App\Http\Middleware\AuthenticateBridge;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;

Route::get('internal/health', static fn () => response('ok', 200, ['Content-Type' => 'text/plain']));

Route::prefix('api/instances/admins')
    ->middleware([EncryptCookies::class, StartSession::class, AdminFormCsrf::class])
    ->controller(AdminSessionController::class)
    ->group(function (): void {
        Route::get('csrf', 'csrf')->block();
        Route::post('sign-in', 'signIn')->block();
        Route::post('sign-out', 'signOut')->block();
    });

// Introspection is read-only. Only the member-login endpoint can mint a bridge cookie.
Route::prefix('internal/auth')->middleware([AuthenticateBridge::class, EncryptCookies::class])
    ->group(function (): void {
        Route::post('oauth-start', [OAuthController::class, 'start']);
        Route::post('oauth-callback', [OAuthController::class, 'callback']);
        Route::post('admin-session', [AdminSessionController::class, 'introspect']);
        Route::post('mail', AuthMailController::class);
        Route::post('member-email-issue', [EmailChangeController::class, 'issue']);
        Route::post('member-email-consume', [EmailChangeController::class, 'consume']);
        Route::post('inbox-state', InboxStateController::class);
        Route::controller(CredentialController::class)->group(function (): void {
            Route::post('member-provision-verifier', 'provision');
            Route::post('member-set-password', 'change')->name('member.password.set');
            Route::post('member-change-password', 'change')->name('member.password.change');
            Route::post('member-operator-password', 'operatorReset');
        });
        Route::controller(MagicCodeController::class)->group(function (): void {
            Route::post('member-magic-issue', 'issue');
            Route::post('member-magic-consume', 'consume');
        });
        Route::controller(PasswordRecoveryController::class)->group(function (): void {
            Route::post('member-reset-issue', 'issue');
            Route::post('member-reset-queued', 'queued');
            Route::post('member-reset-check', 'check');
            Route::post('member-reset-consume', 'consume');
        });
        Route::controller(MemberSessionController::class)->group(function (): void {
            Route::post('member-password', 'password');
            Route::post('member-login', 'login');
            Route::post('member-session', 'introspect');
            Route::post('member-logout', 'logout');
        });
    });
