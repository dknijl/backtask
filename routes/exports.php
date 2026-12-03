<?php

use App\Exports\IssueExportController;
use App\Http\Middleware\MemberFormCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/workspaces/{slug}/export-issues')->middleware(EncryptCookies::class)
    ->controller(IssueExportController::class)->group(function (): void {
        Route::get('/', 'history');
        Route::post('/', 'create')->middleware(MemberFormCsrf::class);
        Route::get('{export}/download', 'download')->whereUuid('export')->name('exports.download');
    });

foreach (array_unique(['pdf-export', trim(dirname(config('document.socket_path')), '/').'/pdf-export']) as $path) {
    Route::post($path, App\Pages\PagePdfController::class)->middleware(EncryptCookies::class);
}
