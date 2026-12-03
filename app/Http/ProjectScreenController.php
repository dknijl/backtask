<?php

namespace App\Http;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\WorkItems\ProjectAccess;
use App\Workspaces\WorkspaceAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ProjectScreenController
{
    public function __invoke(Request $request, MemberSession $session): Response
    {
        if (!$user = $session->user()) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $screen = $request->route('screen');
        $workspace = WorkspaceAccess::resolve($request)->workspace;
        $backtask = str_starts_with($screen, 'backtask-');
        if ($backtask) abort_unless(\App\Backtask\WorkspaceMode::enabled($workspace->id), 404);
        $boot = ['screen' => $screen, 'section' => $request->route('section'), 'workspaceSlug' => $workspace->slug,
            'workspaceRole' => $workspace->role, 'user' => BrowserIdentity::serialize($user),
            'locale' => DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja'];
        if ($project = $request->route('project')) {
            $access = ProjectAccess::resolve($request, allowArchived:true);
            $row = $access->project;
            if ($row->archived_at) return \App\Backtask\ArchivedProject::screen($request,$access);
            $admin = $row->role === 20 || $row->workspace_role === 20;
            $boot += ['projectId' => $project, 'projectIdentifier' => $row->identifier, 'projectRole' => (int) $row->role, 'mayWrite' => $admin];
            if ($screen==='backtask-files') abort_unless(\App\Backtask\ProjectDisplay::get($project)['shared_files'],404);
            if ($backtask) {
                $boot['projectName'] = $row->name;
                $boot['mayWrite'] = $row->role >= 15;
                $boot['wikiId'] = $request->route('wikiId');
                if ($screen === 'backtask-wiki' && $boot['wikiId']) {
                    \App\Backtask\WikiScope::forProject($access)->page($boot['wikiId']);
                }
                if ($screen==='backtask-home') \App\Personal\RecentVisits::record($workspace->id,$user->id,$project,'project',$project);
            }
            abort_if(in_array($screen, ['project-feature', 'estimates', 'automations', 'backtask-integrations'], true) && !$admin, 403);
            if ($screen === 'group-archives') {
                abort_if($row->role < 15, 403);
                $field = $boot['section'] === 'cycles' ? 'cycle_view' : 'module_view';
                abort_unless(DB::table('projects')->where('id',$project)->value($field),404);
                $boot['mayWrite'] = true;
            }
            abort_if($screen === 'intake' && !DB::table('projects')->where('id', $project)->value('intake_view'), 404);
        }
        abort_if(in_array($screen, ['billing','webhooks'], true) && $workspace->role !== 20, 403);
        if ($screen === 'backtask-operations') abort_unless($workspace->role === 20,403);
        if ($screen === 'backtask-teams') {
            abort_if($workspace->role < 15, 403);
            $boot['mayWrite'] = $workspace->role === 20;
        }
        abort_if(in_array($screen, ['settings-projects','project-archives'], true) && $workspace->role < 15, 403);
        if ($screen === 'settings-projects' && !\App\Backtask\WorkspaceMode::enabled($workspace->id)) {
            $first = \App\Workspaces\Projects::visibleTo($workspace, $user)->whereNotNull('pm.id')
                ->whereNull('p.archived_at')->orderBy('p.created_at')->first();
            if ($first) {
                return redirect('/'.rawurlencode($workspace->slug).'/settings/projects/'.$first->id.'/');
            }
        }
        if ($hook = $request->route('hook')) {
            abort_unless(DB::table('webhooks')->where('workspace_id', $workspace->id)->where('id', $hook)
                ->where('is_internal', false)->whereNull('deleted_at')->exists(), 404);
            $boot['section'] = $hook;
        }
        return response()->view('surface', ['surface' => 'web', 'boot' => $boot], headers: ['Cache-Control' => 'private, no-store']);
    }
}
