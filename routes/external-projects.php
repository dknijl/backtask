<?php

use App\Http\ProjectController;
use App\Http\ProjectMemberController;
use App\Http\WorkspaceInvitationController;
use App\WorkItems\AuthenticateApiKey;
use App\Workspaces\ExternalWorkspaceController;
use Illuminate\Support\Facades\Route;

Route::prefix('api/v1')->name('external.')->middleware(AuthenticateApiKey::class)->group(function () {
    Route::get('users/me', [ExternalWorkspaceController::class, 'me'])->name('user.me');
    Route::prefix('workspaces/{slug}')->group(function () {
        foreach (['/', '.json'] as $i => $path) {
            Route::get($path, [ExternalWorkspaceController::class, 'discovery'])->name('workspace.discovery.'.$i);
        }
        foreach (['members', 'members-lite'] as $path) {
            Route::get($path, [ExternalWorkspaceController::class, 'members'])->name('workspace.'.$path);
        }
        foreach (['', '.json'] as $suffix) {
            Route::get('invitations'.$suffix, [WorkspaceInvitationController::class, 'external'])->name('invitations.list'.$suffix);
            Route::post('invitations'.$suffix, [WorkspaceInvitationController::class, 'invite'])->name('invitations.create'.$suffix);
            Route::match(['GET', 'PUT', 'PATCH', 'DELETE'], 'invitations/{id}'.$suffix, [WorkspaceInvitationController::class, 'external'])
                ->whereUuid('id')->name('invitations.detail'.$suffix);
        }
        Route::get('projects-lite', [ExternalWorkspaceController::class, 'projects'])->name('projects.lite');
        Route::get('projects', [ExternalWorkspaceController::class, 'projects'])->name('projects.list');
        Route::post('projects', [ProjectController::class, 'store'])->name('projects.create');
        Route::prefix('projects/{project}')->whereUuid('project')->group(function () {
            Route::get('/', [ExternalWorkspaceController::class, 'projects'])->name('projects.detail');
            Route::patch('/', [ProjectController::class, 'settings'])->name('projects.update');
            Route::delete('/', [ExternalWorkspaceController::class, 'lifecycle'])->name('projects.delete');
            Route::get('summary', [ExternalWorkspaceController::class, 'summary'])->name('projects.summary');
            Route::match(['POST', 'DELETE'], 'archive', [ExternalWorkspaceController::class, 'lifecycle'])->name('projects.archive');
            Route::get('project-members-lite', [ProjectMemberController::class, 'read'])->name('projects.members-lite');
            foreach (['members', 'project-members'] as $path) {
                Route::get($path.'/{id?}', [ProjectMemberController::class, 'read'])->whereUuid('id')->name('projects.'.$path.'.read');
                Route::post($path, [ProjectMemberController::class, 'add'])->name('projects.'.$path.'.add');
                Route::match(['PATCH', 'DELETE'], $path.'/{id}', [ProjectMemberController::class, 'change'])->whereUuid('id')->name('projects.'.$path.'.change');
            }
        });
    });
});
