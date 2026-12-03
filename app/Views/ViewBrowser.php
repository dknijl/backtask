<?php

namespace App\Views;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ViewBrowser
{
    public function __invoke(Request $request, MemberSession $session): Response
    {
        $user = $session->user();
        if (!$user) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $scope = ViewScope::resolve($request);
        if ($request->route('builtin') === 'notified') abort_unless(\App\Backtask\WorkspaceMode::enabled($scope->workspace),404);
        $project = $scope->access?->project->id;
        if ($project) {
            abort_unless(DB::table('projects')->where('id', $project)->value('issue_views_view'), 404);
        }
        $id = $request->route('view');
        if ($id) {
            $scope->views()->where('id', $id)->firstOrFail();
        }
        return response()->view('surface', ['surface' => 'web', 'boot' => ['screen' => 'saved-views',
            'user' => BrowserIdentity::serialize($user), 'workspaceSlug' => $request->route('slug'), 'workspaceRole' => $scope->role,
            'projectId' => $project, 'viewId' => $id, 'section' => $request->route('builtin'), 'locale' => DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja']],
            headers: ['Cache-Control' => 'private, no-store']);
    }
}
