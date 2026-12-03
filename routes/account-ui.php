<?php

use App\Http\MemberProfileController;
use App\Http\NativeBrowserController;
use App\Http\Middleware\MemberFormCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function (): void {
    Route::get('onboarding', [NativeBrowserController::class, 'web'])->name('web.onboarding');
    Route::get('sign-up', [NativeBrowserController::class, 'web'])->name('web.sign-up');
    Route::get('accounts/set-password', [NativeBrowserController::class, 'web'])->name('web.set-password');
    Route::get('settings/profile/{tab}', [NativeBrowserController::class, 'web'])
        ->whereIn('tab', ['general', 'preferences', 'notifications', 'security'])->name('web.profile-tab');
    foreach (['register', 'accounts/sign-up'] as $alias) {
        Route::get($alias, fn (Request $request) => redirect()->route('web.sign-up', $request->query()));
    }
    foreach (['signin', 'login'] as $alias) {
        Route::get($alias, fn (Request $request) => redirect()->route('web.home', $request->query()));
    }
    foreach (['profile/{tab?}', '{workspaceSlug}/settings/account/{tab?}'] as $alias) {
        Route::get($alias, fn (Request $request) => redirect()->to('/settings/profile/'.($request->route('tab') ?? 'general').'/'.($request->getQueryString() ? '?'.$request->getQueryString() : '')))->where('tab', '.*');
    }
    Route::get('api/unsplash', App\Http\CoverGalleryController::class);
    Route::delete('api/users/me', App\Http\DeactivateAccountController::class)->middleware(MemberFormCsrf::class);
    Route::get('api/users/me/notification-preferences', [MemberProfileController::class, 'notifications']);
    Route::patch('api/users/me/notification-preferences', [MemberProfileController::class, 'notifications'])->middleware(MemberFormCsrf::class);
    foreach (['space', 'admin'] as $surface) {
        Route::get(config('plane.'.$surface.'_path').'/{unknown}', static fn () => response()->view('surface', [
            'surface' => $surface, 'boot' => ['screen' => 'not-found', 'locale' => 'ja'],
        ], 404, ['Cache-Control' => 'no-store']))->where('unknown', '.+');
    }
});
