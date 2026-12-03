<?php

namespace App\WorkItems;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class WorkItemBrowserController
{
    public function __invoke(Request $request, MemberSession $session): Response
    {
        if (!$user = $session->user()) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $access = ProjectAccess::resolve($request, allowArchived:true);
        if ($access->project->archived_at) return \App\Backtask\ArchivedProject::screen($request,$access);
        $backtaskLayout = $request->route('backtaskLayout');
        if ($backtaskLayout) abort_unless(\App\Backtask\WorkspaceMode::enabled($access->project->workspace_id), 404);
        if ($backtaskLayout==='gantt') abort_unless(\App\Backtask\ProjectDisplay::get($access->project->id)['gantt'],404);
        $archived = $request->routeIs('web.archived-issues');
        abort_if($archived && $access->project->role < 15, 403);
        if (!$archived && $uuid = $request->route('issue')) {
            $issue = WorkItemRead::one($access, 'id', $uuid);
            return redirect()->route('web.browse', ['slug' => $request->route('slug'),
                'identifier' => $access->project->identifier, 'sequence' => $issue->sequence_id] + $request->query());
        }
        $sequence = $request->route('sequence');
        $boot = ['screen' => $archived ? 'archived-issues' : ($sequence ? 'work-item' : 'issues'), 'workspaceSlug' => $request->route('slug'),
            'projectId' => $access->project->id, 'projectIdentifier' => $access->project->identifier, 'projectName' => $access->project->name,
            'locale' => DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja',
            'user' => BrowserIdentity::serialize($user)];
        $boot['mayWrite'] = $access->project->role >= 15 || $access->project->workspace_role === 20;
        $boot['mayArchive'] = $access->project->role >= 15;
        $boot['issueListPanelEnabled'] = (bool) $access->project->issue_list_panel_enabled;
        $boot['backtaskLayout'] = $backtaskLayout;
        if (!$archived && $sequence === null) {
            $saved = DB::table('project_user_properties')->where('workspace_id', $access->project->workspace_id)->where('project_id', $access->project->id)
                ->where('user_id', $user->id)->whereNull('deleted_at')->first(['display_filters', 'display_properties']);
            if ($saved) {
                $boot['issueDisplay'] = ['filters' => json_decode($saved->display_filters), 'properties' => json_decode($saved->display_properties)];
            }
        }
        if (!$archived && $sequence === null && $request->filled('issue')) {
            $selected = $request->query('issue');
            abort_unless(is_string($selected) && \Illuminate\Support\Str::isUuid($selected), 404);
            $row = WorkItemRead::one($access, 'id', $selected);
            $boot['selectedIssueId'] = $row->id;
            $boot['selectedMayWrite'] = $boot['mayWrite'] || $row->created_by_id === $user->id;
            $boot['selectedMayDelete'] = $access->project->role === 20 || $row->created_by_id === $user->id;
        }
        if ($archived && $id = $request->route('issue')) {
            WorkItemRead::inProject($access->project->workspace_id, $access->project->id, archived: true)->where('i.id', $id)->firstOrFail();
            $boot['issueId'] = $id;
        }
        if ($sequence !== null) {
            if ($destination=\App\Backtask\IssueTransfer::oldDestination($request,$access,(int)$sequence)) return redirect($destination);
            $row = WorkItemRead::one($access, 'sequence_id', $sequence);
            $boot['issueId'] = $row->id;
            $boot['mayDelete'] = $access->project->role === 20 || $row->created_by_id === $user->id;
            $boot['mayWrite'] = $boot['mayWrite'] || $row->created_by_id === $user->id;
        }
        return response()->view('surface', ['surface' => 'web', 'boot' => $boot], headers: ['Cache-Control' => 'private, no-store']);
    }
}
