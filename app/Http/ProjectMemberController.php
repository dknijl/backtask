<?php

namespace App\Http;

use App\Auth\BrowserIdentity;
use App\Auth\MemberSession;
use App\Instance\Settings;
use App\WorkItems\ProjectAccess;
use App\Workspaces\Projects;
use App\Workspaces\ExternalMember;
use App\WorkItems\ProjectCollection;
use App\Workspaces\Workspaces;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response as BrowserResponse;

final class ProjectMemberController
{
    public function browser(Request $request, MemberSession $session): BrowserResponse
    {
        if (!$user = $session->user()) {
            return redirect('/?'.http_build_query(['next_path' => $request->getRequestUri()]));
        }
        $access = ProjectAccess::resolve($request);
        return response()->view('surface', ['surface' => 'web', 'boot' => [
            'screen' => 'project-members', 'workspaceSlug' => $request->route('slug'), 'projectId' => $access->project->id,
            'projectIdentifier' => $access->project->identifier, 'workspaceRole' => (int) $access->project->workspace_role,
            'mayWrite' => $this->canManage($access), 'user' => BrowserIdentity::serialize($user),
            'locale' => DB::table('profiles')->where('user_id', $user->id)->value('language') ?: 'ja',
        ]], headers: ['Cache-Control' => 'private, no-store']);
    }

    public function read(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $directory = $request->routeIs('external.projects.members-lite') && (int) $access->project->role >= 15;
        $query = $this->members($access, $directory)->orderByDesc('m.created_at');
        $detail = $request->route('id');
        if ($access->external) {
            $email = min($access->project->role, $access->project->workspace_role) > 5;
            if ($request->routeIs('external.projects.members-lite')) {
                return ProjectCollection::page($request, $query->orderBy('m.id'), fn ($row) =>
                    ExternalMember::user($row, $email) + ['role' => (int) $row->workspace_role === 5 ? 5 : (int) $row->role,
                        'is_active' => (bool) $row->is_active, 'is_bot' => (bool) $row->is_bot]);
            }
            return response()->json($detail ? ExternalMember::user($query->where('m.id', $detail)->firstOrFail(), $email)
                : $query->get()->map(fn ($row) => ExternalMember::user($row, $email)));
        }
        return response()->json($detail ? $this->resource($query->where('m.id', $detail)->firstOrFail(), $access)
            : $query->get()->map(fn ($row) => $this->resource($row, $access)));
    }

    public function add(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request, true);
            abort_unless($this->canManage($access), 403);
            $input = $access->external ? ['members' => [['member_id' => $request->input('member'), 'role' => $request->input('role', 5)]]] : $request->all();
            $validator = Validator::make($input, [
                'members' => ['required', 'array', 'list', 'min:1'], 'members.*.member_id' => ['required', 'uuid', 'distinct'],
                'members.*.role' => ['required', 'integer', 'in:5,15,20'],
            ]);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $project = $access->project;
            $data = [];
            foreach ($validator->validated()['members'] as $input) {
                $target = Workspaces::members($project->workspace_id)->join('users as u', 'u.id', '=', 'member_id')
                    ->where('u.is_active', true)->where('u.is_bot', false)->where('member_id', $input['member_id'])
                    ->value('role');
                if ($target === null) {
                    ProjectAccess::reject(['error' => 'Each account must be an active member of this workspace.'], 400);
                }
                $role = (int) $input['role'];
                $this->validateRole($role, (int) $target);
                $existing = DB::table('project_members')->where('workspace_id', $project->workspace_id)->where('project_id', $project->id)
                    ->where('member_id', $input['member_id'])->whereNull('deleted_at')->first();
                if ($access->external && $existing && $existing->is_active) {
                    ProjectAccess::reject(['member' => ['User is already a project member.']], 400);
                }
                if ($existing && $existing->is_active && (int) $existing->role !== $role) {
                    $this->authorizeTarget($access, $existing, $role);
                } elseif ((!$existing || !$existing->is_active) && $role === 20 && (int) $project->workspace_role !== 20) {
                    ProjectAccess::denied();
                }
                if (!$existing) {
                    Projects::addMember($project->workspace_id, $project->id, $input['member_id'], $role, $access->actor);
                } elseif (!$existing->is_active || (int) $existing->role !== $role) {
                    DB::table('project_members')->where('id', $existing->id)->update(['is_active' => true, 'role' => $role,
                        'updated_by_id' => $access->actor, 'updated_at' => now()]);
                }
                $row = $this->members($access)->where('m.member_id', $input['member_id'])->firstOrFail();
                \App\Backtask\TeamMembership::keepDirect($row->id);
                if ((!$existing || !$existing->is_active) && Settings::read(['EMAIL_HOST' => config('instance.flags.EMAIL_HOST')])['EMAIL_HOST']) {
                    DB::table('laravel_membership_deliveries')->insert(['id' => (string) Str::uuid(), 'kind' => 'project_addition',
                        'object_id' => $row->id, 'workspace_id' => $project->workspace_id, 'actor_id' => $access->actor]);
                }
                $data[] = $this->resource($row, $access);
            }
            return response()->json($access->external ? $data[0] : $data, 201);
        }, 3);
    }

    public function change(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request, true);
            $leaving = $request->isMethod('POST');
            if (!$leaving && !$this->canManage($access)) {
                ProjectAccess::denied();
            }
            $members = $this->members($access);
            $row = $leaving ? $members->where('m.member_id', $access->actor)->firstOrFail()
                : $members->where('m.id', $request->route('id'))->firstOrFail();
            $role = null;
            if ($request->isMethod('PATCH')) {
                if ($access->external && $request->has('member') && $request->input('member') !== $row->member_id) {
                    ProjectAccess::reject(['member' => ['Membership identities cannot be reassigned.']], 400);
                }
                $raw = $request->input('role');
                if (!in_array($raw, [5, 15, 20, '5', '15', '20'], true)) {
                    return response()->json(['error' => 'A valid project role is required.'], 400);
                }
                $role = (int) $raw;
                $this->validateRole($role, (int) $row->workspace_role);
            }
            if (!$leaving && $row->member_id === $access->actor) {
                return response()->json(['error' => 'Use the leave action to leave a project.'], 400);
            }
            if (!$leaving) {
                $this->authorizeTarget($access, $row, $role);
            }
            if ($leaving) {
                $this->retainAdministrator($access, $row, null);
            }
            \App\Backtask\TeamMembership::keepDirect($row->id);
            DB::table('project_members')->where('id', $row->id)->update(($role === null ? ['is_active' => false] : ['role' => $role])
                + ['updated_at' => now(), 'updated_by_id' => $access->actor]);
            if ($role === null) {
                return response()->noContent();
            }
            $row->role = $role;
            return response()->json($this->resource($row, $access));
        }, 3);
    }

    private function members(ProjectAccess $access, bool $includeInactive = false): Builder
    {
        return DB::table('project_members as m')->join('users as u', 'u.id', '=', 'm.member_id')->join('workspace_members as w', function ($join) {
            $join->on('w.member_id', '=', 'm.member_id')->on('w.workspace_id', '=', 'm.workspace_id');
        })->where('m.workspace_id', $access->project->workspace_id)->where('m.project_id', $access->project->id)
            ->whereNull('m.deleted_at')->whereNull('w.deleted_at')
            ->when(!$includeInactive, fn ($q) => $q->where('w.is_active', true)->where('m.is_active', true)->where('u.is_bot', false)->where('u.is_active', true))
            ->select('m.id','m.member_id','m.project_id','m.role','m.created_at',
                'w.role as workspace_role','m.is_active','u.is_bot','u.first_name','u.last_name','u.display_name','u.email','u.avatar','u.avatar_asset_id');
    }

    private function resource(object $row, ProjectAccess $access): array
    {
        if ($access->external) {
            return ['id' => $row->id, 'member' => $row->member_id, 'role' => (int) $row->workspace_role === 5 ? 5 : (int) $row->role];
        }
        $member = ['id' => $row->member_id, 'first_name' => $row->first_name, 'last_name' => $row->last_name, 'display_name' => $row->display_name,
            'avatar_url' => $row->avatar_asset_id ? '/api/assets/v2/static/'.$row->avatar_asset_id.'/' : ($row->avatar ?: null)];
        if (min($access->project->role, $access->project->workspace_role) > 5) {
            $member['email'] = $row->email;
        }
        return ['id' => $row->id, 'member' => $member, 'project' => $row->project_id, 'role' => (int) $row->workspace_role === 5 ? 5 : (int) $row->role,
            'workspace_role' => (int) $row->workspace_role, 'original_role' => (int) $row->role, 'created_at' => $row->created_at];
    }

    private function canManage(ProjectAccess $access): bool
    {
        $project = $access->project;
        return (int) $project->workspace_role === 20 || ((int) $project->workspace_role >= 15 && (int) $project->role === 20);
    }

    private function authorizeTarget(ProjectAccess $access, object $target, ?int $role): void
    {
        if ($target->member_id === $access->actor || ((int) $access->project->workspace_role !== 20 && ((int) $target->role === 20 || $role === 20))) {
            ProjectAccess::denied();
        }
        $this->retainAdministrator($access, $target, $role);
    }

    private function retainAdministrator(ProjectAccess $access, object $target, ?int $role): void
    {
        if ((int) $target->role !== 20 || $role === 20) {
            return;
        }
        $other = Projects::hasOtherAdmin($access->project->workspace_id, $access->project->id, $target->id);
        if (!$other) {
            ProjectAccess::reject(['error' => 'The project must retain an administrator.'], 400);
        }
    }

    private function validateRole(int $role, int $workspace): void
    {
        if (!Projects::compatibleMemberRole($workspace,$role)) {
            ProjectAccess::reject(['error' => 'Project role must be compatible with the workspace role.'], 400);
        }
    }
}
