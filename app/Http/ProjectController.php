<?php

namespace App\Http;

use App\Personal\RecentVisits;
use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\Jobs\ProjectCreated;
use App\WorkItems\ProjectAccess;
use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Validator;
use App\Workspaces\ExternalProjectDirectory;
use App\Workspaces\WorkspaceAccess;
use App\Workspaces\ProjectInput;
use App\Webhooks\DomainWebhooks;

final class ProjectController
{
    private const FLAGS = ['cycle_view', 'module_view', 'intake_view', 'page_view', 'issue_views_view', 'issue_list_panel_enabled',
        'guest_view_all_features', 'is_time_tracking_enabled', 'is_issue_type_enabled', 'inbox_view'];

    public function index(string $slug, MemberSession $session): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        $workspace = Workspaces::visibleTo($user)->where('w.slug', $slug)->first();
        abort_unless($workspace, 403);
        $projects = Projects::visibleTo($workspace, $user)->select([
            'p.id', 'p.name', 'p.identifier', 'p.cover_image as cover_image_url', 'p.cover_image_asset_id', 'p.logo_props', 'pm.role as member_role', 'p.archived_at', 'p.workspace_id as workspace',
            'p.cycle_view', 'p.issue_views_view', 'p.module_view', 'p.page_view', 'p.issue_list_panel_enabled',
            'p.intake_view as inbox_view', 'p.guest_view_all_features', 'p.project_lead_id as project_lead', 'p.network',
            'p.created_at', 'p.updated_at', 'p.created_by_id as created_by', 'p.updated_by_id as updated_by',
        ])->selectSub(DB::table('workspace_members as lead_member')->join('users as lead', 'lead.id', '=', 'lead_member.member_id')
            ->whereColumn('lead_member.workspace_id', 'p.workspace_id')->whereColumn('lead.id', 'p.project_lead_id')
            ->whereNull('lead_member.deleted_at')->where('lead_member.is_active', true)->where('lead.is_active', true)
            ->select('lead.display_name')->limit(1), 'lead_name')->selectSub(DB::table('project_members as m')->join('users as person', 'person.id', '=', 'm.member_id')
            ->join('workspace_members as team_member', fn ($join) => $join->on('team_member.member_id', '=', 'm.member_id')
                ->on('team_member.workspace_id', '=', 'm.workspace_id'))
            ->whereNull('team_member.deleted_at')->where('team_member.is_active', true)
            ->whereColumn('m.project_id', 'p.id')->whereColumn('m.workspace_id', 'p.workspace_id')
            ->whereNull('m.deleted_at')->where('m.is_active', true)->where('person.is_active', true)->where('person.is_bot', false)
            ->selectRaw('count(*)'), 'total_members')->selectSub(DB::table('project_members as previous')->whereColumn('previous.project_id', 'p.id')
            ->whereColumn('previous.workspace_id', 'p.workspace_id')->where('previous.member_id', $user->id)
            ->selectRaw('count(*)'), 'previous_memberships')->selectSub(DB::table('intake_issues')->whereColumn('project_id', 'p.id')->whereNull('deleted_at')->where('status', -2)
            ->selectRaw('count(*)'), 'intake_count')
            ->selectSub(DB::table('project_user_properties')->whereColumn('project_id', 'p.id')->where('user_id', $user->id)
                ->whereNull('deleted_at')->select('sort_order')->limit(1), 'sort_order')
            ->selectSub(DB::table('user_favorites')->whereColumn('workspace_id','p.workspace_id')->whereColumn('project_id','p.id')
                ->whereColumn('entity_identifier','p.id')->where('entity_type','project')->where('user_id',$user->id)->whereNull('deleted_at')->select('id')->limit(1), 'favorite_id')
            ->orderByDesc('p.created_at')->get();
        foreach ($projects as $project) {
            if ($project->cover_image_asset_id) {
                $project->cover_image_url = '/api/assets/v2/static/'.$project->cover_image_asset_id.'/';
            }
            unset($project->cover_image_asset_id);
            $project->logo_props = json_decode($project->logo_props);
            $project->can_join = !$project->archived_at && !$project->previous_memberships && $workspace->role >= 15
                && ((int) $workspace->role === 20 || (int) $project->network === 2);
            unset($project->previous_memberships);
            if ((int) $workspace->role === 5 && $project->member_role !== null) {
                $project->member_role = 5;
            }
            foreach (self::FLAGS as $flag) {
                if (property_exists($project, $flag)) {
                    $project->$flag = (bool) $project->$flag;
                }
            }
        }
        return response()->json($projects);
    }

    public function store(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $access = WorkspaceAccess::resolve($request, true);
            abort_unless($access->workspace->role >= \App\Backtask\WorkspacePreferences::createRole($access->workspace->id), 403);
            $input = ProjectInput::columns($request, $access->workspace->id);
            $id = Projects::create($access->workspace, $access->user->id, $input);
            \App\Backtask\ProjectConfiguration::initialize($request,$id);
            Queue::connection('database')->pushOn('domain', new ProjectCreated($id, $access->user->id, config('plane.web_url')));
            $data = $request->routeIs('external.*') ? (new ExternalProjectDirectory($access))->one($id)
                : $this->resource($access->workspace, $access->user, $id);
            return response()->json($data, 201);
        }, 3);
    }

    public function join(string $slug, Request $request, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $session, $slug) {
            $user = $session->lockedUser();
            abort_unless($user, 401);
            $workspace = Workspaces::visibleTo($user)->where('w.slug', $slug)->lockForUpdate()->first();
            abort_unless($workspace && $workspace->role >= 15, 403);
            $validator = Validator::make($request->all(), ['project_ids' => ['required', 'array', 'list', 'min:1'],
                'project_ids.*' => ['required', 'uuid', 'distinct']]);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $ids = $validator->validated()['project_ids'];
            $projects = DB::table('projects')->whereNull('deleted_at')->whereNull('archived_at')
                ->where('workspace_id', $workspace->id)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', 'network']);
            if ($projects->count() !== count($ids)) {
                ProjectAccess::denied();
            }
            foreach ($projects as $project) {
                $previous = DB::table('project_members')->where('workspace_id', $workspace->id)->where('project_id', $project->id)
                    ->where('member_id', $user->id)->orderByDesc('created_at')->get(['id', 'deleted_at', 'is_active']);
                if ($active = $previous->first(fn ($row) => !$row->deleted_at && $row->is_active)) {
                    if ((int) $project->network === 2 || (int) $workspace->role === 20) {
                        \App\Backtask\TeamMembership::keepDirect($active->id);
                    }
                    continue;
                }
                if ($previous->isNotEmpty() || ((int) $project->network !== 2 && (int) $workspace->role !== 20)) {
                    ProjectAccess::denied();
                }
                Projects::addMember($workspace->id, $project->id, $user->id, (int) $workspace->role, $user->id);
            }
            return response()->json(['message' => 'Projects joined successfully'], 201);
        }, 3);
    }

    public function settings(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $writing = $request->isMethod('PATCH');
            $scope = WorkspaceAccess::resolve($request, $writing);
            $access = ProjectAccess::resolve($request, $writing, $request->routeIs('external.*'));
            $project = $access->project->id;
            if ($writing) {
                abort_unless((int) $scope->workspace->role === 20 || (int) $access->project->role === 20, 403);
                $rows = DB::table('projects')->where('workspace_id', $scope->workspace->id)->where('id', $project);
                $before = (clone $rows)->firstOrFail();
                if ($before->archived_at) {
                    ProjectAccess::reject(['error' => 'Archived project cannot be updated'], 400);
                }
                $changes = ProjectInput::columns($request, $scope->workspace->id, $project);
                if ($changes) {
                    if (array_key_exists('cover_image', $changes) && $before->cover_image_asset_id) {
                        DB::table('file_assets')->where('id', $before->cover_image_asset_id)->where('project_id', $project)
                            ->where('workspace_id', $scope->workspace->id)->where('entity_type', 'PROJECT_COVER')
                            ->update(['deleted_at' => now(), 'updated_at' => now(), 'updated_by_id' => $scope->user->id]);
                        $changes['cover_image_asset_id'] = null;
                    }
                    $rows->update($changes + ['updated_at' => now(), 'updated_by_id' => $scope->user->id]);
                    if (isset($changes['identifier'])) {
                        DB::table('project_identifiers')->where('workspace_id', $scope->workspace->id)->where('project_id', $project)
                            ->whereNull('deleted_at')->update(['name' => $changes['identifier'], 'updated_at' => now(), 'updated_by_id' => $scope->user->id]);
                    }
                    if (isset($changes['timezone']) && $changes['timezone'] !== $before->timezone) {
                        Projects::retimeIntakeSnoozes($scope->workspace->id, $project, $before->timezone, $changes['timezone']);
                    }
                    if ($changes['intake_view'] ?? $before->intake_view) {
                        Projects::ensureIntake($scope->workspace->id, $project, $changes['name'] ?? $before->name, $scope->user->id);
                    }
                    $after = (clone $rows)->firstOrFail();
                    $activity = [];
                    foreach (array_keys($changes) as $field) {
                        $activity[$field] = [$before->$field, $after->$field];
                    }
                    DomainWebhooks::record($access, 'project', $project, 'updated', $activity);
                }
            }
            if (!$writing && !$access->external) {
                RecentVisits::record($scope->workspace->id, $scope->user->id, $project, 'project', $project);
            }
            return response()->json($access->external ? (new ExternalProjectDirectory($scope))->one($project)
                : $this->resource($scope->workspace, $scope->user, $project));
        }, 3);
    }

    private function resource(object $workspace, PlaneUser $user, string $id): array
    {
        $project = (array) Projects::visibleTo($workspace, $user)->where('p.id', $id)->first();
        foreach (['created_by', 'updated_by', 'workspace', 'project_lead', 'default_assignee', 'cover_image_asset', 'estimate', 'default_state'] as $field) {
            $project[$field] = $project[$field.'_id'];
            unset($project[$field.'_id']);
        }
        foreach (array_intersect(self::FLAGS, array_keys($project)) as $flag) {
            $project[$flag] = (bool) $project[$flag];
        }
        if ((int) $workspace->role === 5) {
            $project['member_role'] = 5;
        }
        $project['logo_props'] = json_decode($project['logo_props']);
        $members = DB::table('project_members as pm')->join('users as u', 'u.id', '=', 'pm.member_id')
            ->join('workspace_members as wm', function ($join) {
                $join->on('wm.workspace_id', '=', 'pm.workspace_id')->on('wm.member_id', '=', 'pm.member_id');
            })->where('pm.workspace_id', $workspace->id)->whereNull('wm.deleted_at')->where('wm.is_active', true)
            ->where('u.is_active', true)->where('pm.project_id', $id)->where('u.is_bot', false)->whereNull('pm.deleted_at')->where('pm.is_active', true)
            ->orderByDesc('pm.created_at')->pluck('pm.member_id');
        return $project + [
            'members' => $members, 'is_favorite' => false, 'sort_order' => DB::table('project_user_properties')
                ->where('project_id', $id)->where('user_id', $user->id)->value('sort_order'),
            'cover_image_url' => $project['cover_image_asset'] ? '/api/assets/v2/static/'.$project['cover_image_asset'].'/' : $project['cover_image'], 'inbox_view' => $project['intake_view'],
            'anchor' => null, 'next_work_item_sequence' => 1 + (int) DB::table('issue_sequences')
                ->where('workspace_id', $workspace->id)->where('project_id', $id)->whereNull('deleted_at')->max('sequence'),
        ];
    }
}
