<?php

namespace App\Workspaces;

use App\Webhooks\DomainWebhooks;
use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class ExternalWorkspaceController
{
    public function me(Request $request): JsonResponse
    {
        return response()->json(ExternalMember::user(DB::table('users')->where('id', $request->attributes->get('key_user'))->where('is_active', true)->firstOrFail()));
    }

    public function discovery(Request $request): JsonResponse
    {
        $scope = WorkspaceAccess::resolve($request);
        return response()->json(['invitations' => url('/api/v1/workspaces/'.rawurlencode($scope->workspace->slug).'/invitations').'/']);
    }

    public function members(Request $request): JsonResponse
    {
        $scope = WorkspaceAccess::resolve($request);
        abort_unless($scope->workspace->role >= 15, 403);
        $rows = DB::table('workspace_members')->where('workspace_members.workspace_id', $scope->workspace->id)->whereNull('workspace_members.deleted_at')
            ->join('users as u', 'u.id', '=', 'member_id')
            ->orderByDesc('workspace_members.created_at')->orderBy('u.id')->select('u.id', 'u.email', 'u.avatar', 'u.avatar_asset_id',
                'u.display_name', 'u.first_name', 'u.last_name', 'u.is_bot', 'workspace_members.role', 'workspace_members.is_active');
        if ($request->routeIs('external.workspace.members-lite')) {
            return ProjectCollection::page($request, $rows, fn ($u) => ExternalMember::user($u) + ['role' => $u->role, 'is_active' => (bool) $u->is_active, 'is_bot' => (bool) $u->is_bot]);
        }
        return response()->json($rows->get()->map(fn ($u) => ExternalMember::user($u) + ['role' => $u->role]));
    }

    public function projects(Request $request): JsonResponse
    {
        $directory = new ExternalProjectDirectory(WorkspaceAccess::resolve($request));
        if ($id = $request->route('project')) {
            return response()->json($directory->one($id, $request));
        }
        return $directory->listing($request, $request->routeIs('external.projects.lite'));
    }

    public function impact(Request $request): JsonResponse
    {
        $access=ProjectAccess::resolve($request,allowArchived:true);
        abort_unless(\App\Backtask\WorkspaceMode::enabled($access->project->workspace_id),404);
        abort_unless($access->project->role===20 || $access->project->workspace_role===20,403);
        $scope=['workspace_id'=>$access->project->workspace_id,'project_id'=>$access->project->id];
        $counts=[];
        foreach (['issues'=>'issues','pages'=>'project_pages','wiki'=>'backtask_wiki_pages','members'=>'project_members','attachments'=>'file_assets'] as $key=>$table) {
            $counts[$key]=DB::table($table)->where($scope)->whereNull('deleted_at')
                ->when($key==='members',fn($q)=>$q->where('is_active',true))->count();
        }
        return response()->json($counts);
    }

    public function lifecycle(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request, true, true);
            $archive = $request->routeIs('external.projects.archive', 'web.projects.archive');
            $requiredRole = $archive && !\App\Backtask\WorkspaceMode::enabled($access->project->workspace_id) ? 15 : 20;
            abort_unless((int) $access->project->workspace_role === 20 || (int) $access->project->role >= $requiredRole, 403);
            $scope = ['workspace_id' => $access->project->workspace_id, 'project_id' => $access->project->id];
            $date = now()->format('Y-m-d H:i:s.uP');
            $audit = ['updated_at' => now(), 'updated_by_id' => $access->actor];
            $rows = DB::table('projects')->where('workspace_id', $scope['workspace_id'])->where('id', $scope['project_id']);
            if ($archive) {
                $rows->update(['archived_at' => $request->isMethod('POST') ? $date : null] + $audit);
            } else {
                $rows->update(['deleted_at' => $date] + $audit);
                Projects::retireChildren($scope['workspace_id'], $scope['project_id'], $date);
                DomainWebhooks::record($access, 'project', $scope['project_id'], 'deleted');
            }
            if (\App\Backtask\WorkspaceMode::enabled($scope['workspace_id'])) {
                $action=$archive ? ($request->isMethod('POST')?'archived':'restored') : 'deleted';
                // Workspace administrators retain a deletion receipt after the project's memberships retire.
                DB::table('backtask_audit_events')->insert(['id'=>(string)\Illuminate\Support\Str::uuid(),
                    'workspace_id'=>$scope['workspace_id'],'project_id'=>null,'actor_id'=>$access->actor,
                    'action'=>'project.'.$action,'target_id'=>$scope['project_id'],'status'=>204,'created_at'=>$date]);
            }
            if ($archive && $request->isMethod('POST')) {
                DB::table('user_favorites')->where($scope)->whereNull('deleted_at')->update(['deleted_at' => $date] + $audit);
            }
            return response()->noContent();
        }, 3);
    }

    public function summary(Request $request): JsonResponse
    {
        $scope = WorkspaceAccess::resolve($request);
        abort_unless($scope->workspace->role >= 15, 403);
        $id = $request->route('project');
        $rows = Projects::visibleTo($scope->workspace, $scope->user)->where('p.id', $id)
            ->when((int) $scope->workspace->role !== 20, fn ($q) => $q->whereNotNull('pm.id'))->select('p.id', 'p.name', 'p.identifier');
        $tables = ['members' => 'project_members', 'states' => 'states', 'labels' => 'labels', 'cycles' => 'cycles', 'modules' => 'modules',
            'issues' => 'issues', 'intakes' => 'intake_issues', 'pages' => 'project_pages'];
        $fields = $request->query('fields', '');
        abort_unless(is_string($fields), 400);
        $tables = array_intersect_key($tables, array_flip(array_map('trim', explode(',', $fields)))) ?: $tables;
        foreach ($tables as $field => $table) {
            $counts = DB::table($table.' as c')->whereColumn('c.project_id', 'p.id')->whereColumn('c.workspace_id', 'p.workspace_id')->whereNull('c.deleted_at');
            if ($field === 'members') {
                $counts->where('c.is_active', true);
            } elseif ($field === 'states') {
                $counts->where('c.group', '!=', 'triage');
            } elseif ($field === 'issues') {
                $counts->whereNotExists(fn ($q) => $q->from('states')->whereColumn('states.id', 'c.state_id')->where('states.group', 'triage'));
            }
            $rows->selectSub($counts->selectRaw('count(*)'), $field);
        }
        $row = (array) $rows->firstOrFail();
        return response()->json(array_diff_key($row, $tables) + ['counts' => array_intersect_key($row, $tables)]);
    }
}
