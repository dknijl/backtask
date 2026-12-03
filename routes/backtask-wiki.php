<?php

use App\Backtask\WikiAttachments;
use App\Backtask\WikiController;
use App\Backtask\WikiImport;
use App\Http\Middleware\MemberFormCsrf;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::prefix('api/workspaces/{slug}/projects/{project}/wiki')->middleware(EncryptCookies::class)->whereUuid(['project','page','asset'])->group(function () {
    Route::get('/', [WikiController::class, 'index']);
    Route::get('links', [WikiController::class, 'links']);
    Route::get('{page}', [WikiController::class, 'read']);
    Route::get('{page}/versions', [WikiController::class, 'versions']);
    Route::get('{page}/versions/{version}', [WikiController::class, 'versions'])->whereNumber('version');
    Route::get('{page}/diff', [WikiController::class, 'diff']);
    Route::get('{page}/pdf', [WikiController::class, 'pdf']);
    Route::get('{page}/attachments', [WikiAttachments::class, 'index']);
    Route::get('{page}/attachments/{asset}', [WikiAttachments::class, 'download']);
    Route::middleware(MemberFormCsrf::class)->group(function () {
        Route::post('/', [WikiController::class, 'write']);
        Route::post('preview', [WikiController::class, 'preview']);
        Route::patch('{page}', [WikiController::class, 'write']);
        Route::delete('{page}', [WikiController::class, 'delete']);
        Route::post('{page}/restore', [WikiController::class, 'undelete']);
        Route::post('{page}/versions/{version}/restore', [WikiController::class, 'write'])->whereNumber('version');
        Route::put('{page}/preferences', [WikiController::class, 'preferences']);
        Route::post('{page}/attachments', [WikiAttachments::class, 'upload']);
        Route::delete('{page}/attachments/{asset}', [WikiAttachments::class, 'remove']);
        Route::post('{page}/copy-document', \App\Pages\WikiToDocument::class);
        Route::post('import', [WikiImport::class, 'handle']);
    });
});
