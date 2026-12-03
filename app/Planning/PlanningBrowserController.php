<?php

namespace App\Planning;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class PlanningBrowserController
{
    public function __invoke(Request $request, MemberSession $session): Response
    {
        $user = $session->user();
        if (!$user) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $id = $request->route('group');
        $group = PlanningGroup::resolve($request, allowGuest: !$id);
        abort_unless(DB::table('projects')->where('id', $group->access->project->id)->value($group->entity.'_view'), 404);
        if ($id) {
            abort_if($group->find($id)->archived_at, 404);
        }
        $boot = ['screen' => $group->table, 'projectId' => $group->access->project->id, 'workspaceSlug' => $request->route('slug'),
            'projectIdentifier' => $group->access->project->identifier, 'groupId' => $id,
            'mayWrite' => min($group->access->project->role, $group->access->project->workspace_role) >= 15,
            'user' => BrowserIdentity::serialize($user), 'locale' => DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja'];
        return response()->view('surface', ['surface' => 'web', 'boot' => $boot], headers: ['Cache-Control' => 'private, no-store']);
    }
}
