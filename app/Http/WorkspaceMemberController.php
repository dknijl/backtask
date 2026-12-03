<?php

namespace App\Http;

use App\Auth\MemberSession;
use App\Auth\PlaneUser;
use App\Workspaces\Workspaces;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class WorkspaceMemberController
{
    public function index(string $slug, MemberSession $session, ?string $id=null): JsonResponse
    {
        $user = $session->user();
        abort_unless($user, 401);
        $workspace = Workspaces::visibleTo($user)->where('w.slug', $slug)->first();
        abort_unless($workspace, 403);
        $guest = $workspace->role <= 5;
        $rows=$this->rows($workspace->id)->when($guest, fn ($members) => $members->where('m.is_active', true)->where('u.is_active', true)->where('u.is_bot', false));
        if($id)return response()->json($this->resource($rows->where('m.id',$id)->firstOrFail(),$guest));
        return response()->json($rows->orderByDesc('m.created_at')->get()
            ->map(fn (object $row) => $this->resource($row, $guest)));
    }

    public function add(Request $request, string $slug, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $slug, $session) {
            $user = $session->lockedUser();
            abort_unless($user, 401);
            $workspace = Workspaces::visibleTo($user)->where('w.slug', $slug)->lockForUpdate()->first();
            abort_unless($workspace && (int) $workspace->role === 20, 403);
            $email = $request->input('email');
            $role = $request->input('role');
            if (!is_string($email) || !filter_var(trim($email), FILTER_VALIDATE_EMAIL) || !in_array($role, [5,15,20,'5','15','20'], true)) {
                return response()->json(['error' => 'An email and workspace role are required.'], 400);
            }
            $target = PlaneUser::where('email', mb_strtolower(trim($email)))->where('is_active', true)->where('is_bot', false)->first();
            if (!$target) {
                return response()->json(['error' => 'No active account with that email address.'], 404);
            }
            $membership = $this->rows($workspace->id)->where('m.member_id', $target->id)->first();
            DB::table('workspace_member_invites')->where('workspace_id', $workspace->id)->where('email', $target->email)
                ->whereNull('deleted_at')->update(['deleted_at' => now()->format('Y-m-d H:i:s.uP'), 'updated_by_id' => $user->id, 'updated_at' => now()]);
            if ($membership && $membership->is_active) {
                return response()->json($this->resource($membership, false));
            }
            if ($membership) {
                DB::table('workspace_members')->where('id', $membership->id)->update(['is_active' => true, 'role' => (int) $role,
                    'updated_by_id' => $user->id, 'updated_at' => now()]);
            } else {
                Workspaces::addMember($workspace->id, $target->id, (int) $role, $user->id);
            }
            $row = $this->rows($workspace->id)->where('m.member_id', $target->id)->firstOrFail();
            return response()->json($this->resource($row, false), 201);
        }, 3);
    }

    public function change(string $slug, string $id, Request $request, MemberSession $session): JsonResponse|Response
    {
        return DB::transaction(function () use ($slug, $id, $request, $session): JsonResponse|Response {
            $user = $session->lockedUser();
            abort_unless($user, 401);
            $workspace = Workspaces::visibleTo($user)->where('w.slug', $slug)->lockForUpdate()->first();
            abort_unless($workspace && $workspace->role === 20, 403);
            $member = $this->rows($workspace->id)->where('m.id', $id)->where('m.is_active', true)->where('u.is_bot', false)->first();
            abort_unless($member, 404);
            if ($member->member_id === $user->id) {
                return response()->json(['error' => 'You cannot change your own workspace membership.'], 400);
            }
            $remove = $request->isMethod('delete');
            $changes = $request->except('csrfmiddlewaretoken');
            if (!$remove && (array_keys($changes) !== ['role'] || !in_array($changes['role'], [5, 15, 20, '5', '15', '20'], true))) {
                return response()->json(['error' => 'Only the role of a workspace member can be updated'], 400);
            }
            $isGuest = !$remove && (int) $changes['role'] === 5;
            $projectRoles = DB::table('project_members')->whereNull('deleted_at')->where('workspace_id', $workspace->id)->where('member_id', $member->member_id);
            if ($isGuest || $remove) {
                $onlyAdmin = $this->isSoleProjectAdmin($projectRoles);
                if ($onlyAdmin) {
                    return response()->json(['error' => 'The member must leave their single-member project or add another administrator.'], 400);
                }
                $projectRoles->update(($remove ? ['is_active' => false] : ['role' => 5]) + ['updated_at' => now()]);
            }
            DB::table('workspace_members')->where('id', $id)->update(($remove ? ['is_active' => false] : ['role' => (int) $changes['role']]) +
                ['updated_by_id' => $user->id, 'updated_at' => now()]);
            if ($remove) {
                return response()->noContent();
            }
            $row = $this->rows($workspace->id)->where('m.id', $id)->first();
            return response()->json($this->resource($row, false));
        });
    }

    public function leave(string $slug, MemberSession $session): JsonResponse|Response
    {
        return DB::transaction(function () use ($slug, $session) {
            $user = $session->lockedUser() ?? abort(401);
            $workspace = Workspaces::visibleTo($user)->where('w.slug', $slug)->lockForUpdate()->first() ?? abort(403);
            if ($workspace->role === 20 && !$this->rows($workspace->id)->where('m.role', 20)->where('m.member_id','!=',$user->id)
                ->where('m.is_active',true)->where('u.is_active',true)->where('u.is_bot',false)->exists()) {
                return response()->json(['error'=>'Promote another workspace administrator before leaving.','code'=>'last_workspace_admin'],400);
            }
            $projectRoles = DB::table('project_members')->where('workspace_id',$workspace->id)->where('member_id',$user->id)->whereNull('deleted_at');
            if ($this->isSoleProjectAdmin($projectRoles)) {
                return response()->json(['error'=>'Promote another project administrator before leaving.','code'=>'last_project_admin'],400);
            }
            $retired = ['updated_at'=>now(),'updated_by_id'=>$user->id,'is_active'=>false];
            $projectRoles->where('is_active',true)->update($retired);
            DB::table('workspace_members')->where('workspace_id',$workspace->id)->where('member_id',$user->id)
                ->whereNull('deleted_at')->where('is_active',true)->update($retired);
            DB::table('profiles')->where('user_id',$user->id)->where('last_workspace_id',$workspace->id)->update(['last_workspace_id'=>null]);
            return response()->noContent();
        },3);
    }

    private function isSoleProjectAdmin(Builder $projectRoles): bool
    {
        return (clone $projectRoles)->where('role', 20)->where('is_active', true)
                    ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('project_members as other')
                        ->join('workspace_members as wm', function ($join) {
                            $join->on('wm.workspace_id', '=', 'other.workspace_id')->on('wm.member_id', '=', 'other.member_id');
                        })->join('users as u', 'u.id', '=', 'other.member_id')->where('u.is_active', true)->where('u.is_bot', false)
                        ->whereNull('wm.deleted_at')->where('wm.is_active', true)->where('wm.role', '>=', 15)
                        ->whereColumn('other.project_id', 'project_members.project_id')->whereColumn('other.workspace_id', 'project_members.workspace_id')
                        ->whereColumn('other.member_id', '!=', 'project_members.member_id')->whereNull('other.deleted_at')->where('other.is_active', true)->where('other.role', 20))
                    ->exists();
    }

    private function rows(string $workspace): Builder
    {
        return DB::table('workspace_members as m')->join('users as u', 'u.id', '=', 'm.member_id')
            ->where('m.workspace_id', $workspace)->whereNull('m.deleted_at')
            ->select('m.id', 'm.created_at', 'm.role', 'm.member_id', 'm.is_active', 'u.first_name', 'u.last_name',
                'u.display_name', 'u.avatar', 'u.avatar_asset_id', 'u.is_bot', 'u.email', 'u.last_login_medium');
    }

    private function resource(object $row, bool $guest): array
    {
        $member = ['id' => $row->member_id, 'first_name' => $row->first_name, 'last_name' => $row->last_name,
            'display_name' => $row->display_name, 'avatar' => $row->avatar, 'is_bot' => (bool) $row->is_bot,
            'avatar_url' => $row->avatar_asset_id ? '/api/assets/v2/static/'.$row->avatar_asset_id.'/' : ($row->avatar ?: null)];
        if (!$guest) {
            $member += ['email' => $row->email, 'last_login_medium' => $row->last_login_medium];
        }
        $result = ['id' => $row->id, 'member' => $member, 'role' => $row->role];
        return $guest ? $result : $result + ['is_active' => (bool) $row->is_active, 'created_at' => $row->created_at];
    }
}
