<?php

namespace App\Backtask;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ArchivedProject
{
    public static function screen(Request $request, ProjectAccess $scope): Response
    {
        $project = $scope->project;
        abort_unless($project->archived_at && WorkspaceMode::enabled($project->workspace_id), 403);
        $user = app(MemberSession::class)->user();
        $items = WorkItemRead::query($scope, null)->select('i.id','i.sequence_id','i.name','i.priority','i.target_date','s.name as state');
        $detail = null;
        if ($request->route('sequence') !== null || $request->route('issue') || $request->query('issue')) {
            $selected = clone $items;
            if ($request->route('sequence') !== null) $selected->where('i.sequence_id', $request->route('sequence'));
            else {
                $id = $request->route('issue') ?? $request->query('issue');
                abort_unless(is_string($id) && \Illuminate\Support\Str::isUuid($id),404);
                $selected->where('i.id',$id);
            }
            $detail = $selected->addSelect('i.description_stripped')->firstOrFail();
        }
        $page = $detail ? null : $items->orderByDesc('i.sequence_id')->simplePaginate(50);
        $boot = ['screen'=>'backtask-archived-project', 'workspaceSlug'=>$request->route('slug'),
            'workspaceRole'=>(int)$project->workspace_role, 'user'=>BrowserIdentity::serialize($user),
            'locale'=>DB::table('profiles')->where('user_id',$user->id)->value('language') ?: 'ja',
            'archive'=>['project'=>$project->id, 'name'=>$project->name, 'identifier'=>$project->identifier, 'date'=>$project->archived_at,
                'mayRestore'=>$project->workspace_role === 20 || $project->role === 20, 'issue'=>$detail,
                'items'=>$page?->items() ?? [], 'number'=>$page?->currentPage() ?? 1, 'more'=>$page?->hasMorePages() ?? false]];
        return response()->view('surface', ['surface'=>'web','boot'=>$boot], headers:['Cache-Control'=>'private, no-store']);
    }
}
