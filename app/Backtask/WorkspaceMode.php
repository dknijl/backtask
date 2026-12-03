<?php

namespace App\Backtask;

use App\Workspaces\WorkspaceAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class WorkspaceMode
{
    public static function optedOutWorkspaceIds(): Builder
    {
        return DB::table('backtask_workspace_modes')->where('enabled', false)->select('workspace_id');
    }

    private static function enabledWorkspaces(): Builder
    {
        return DB::table('workspaces')->whereNull('deleted_at')->whereNotIn('id', self::optedOutWorkspaceIds());
    }

    public static function enabled(string $workspaceId): bool
    {
        return self::enabledWorkspaces()->where('id', $workspaceId)->exists();
    }

    public function compose(View $view): void
    {
        ['boot' => $boot, 'surface' => $surface] = $view->getData();
        if ($surface !== 'web' || empty($boot['workspaceSlug']) || empty($boot['user'])) return;
        $workspace = self::enabledWorkspaces()->where('slug', $boot['workspaceSlug'])->value('id');
        $boot['backtask']=(bool)$workspace;
        if ($workspace && isset($boot['workspaceRole'])) {
            $boot['mayCreateProject']=(int)$boot['workspaceRole'] >= (int) WorkspacePreferences::get($workspace)['project_creation_role'];
        }
        if ($boot['backtask'] && !empty($boot['projectId'])) $boot['projectDisplay']=ProjectDisplay::get($boot['projectId']);
        $view->with('boot', $boot);
    }

    public function __invoke(Request $request): JsonResponse
    {
        if ($request->isMethod('GET')) {
            return response()->json(['enabled'=>self::enabled(WorkspaceAccess::resolve($request)->workspace->id)]);
        }
        return DB::transaction(function () use ($request): JsonResponse {
            $workspace = WorkspaceAccess::resolve($request, true)->workspace;
            abort_unless($workspace->role === 20, 403);
            $request->validate(['enabled'=>'required|boolean']);
            $enabled = $request->boolean('enabled');
            if ($enabled && !\Illuminate\Support\Facades\Schema::hasColumns('backtask_wiki_versions',['page_id','version','snapshot','created_by','created_at'])) {
                return response()->json(['error'=>'wiki_history_unavailable'],503);
            }
            DB::table('backtask_workspace_modes')->upsert([['workspace_id'=>$workspace->id,'enabled'=>$enabled]],'workspace_id',['enabled']);
            return response()->json(['enabled'=>$enabled]);
        }, 3);
    }
}
