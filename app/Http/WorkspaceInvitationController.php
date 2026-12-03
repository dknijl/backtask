<?php

namespace App\Http;

use App\Auth\MemberSession;
use App\Instance\Settings;
use App\Workspaces\Workspaces;
use App\Workspaces\WorkspaceAccess;
use App\WorkItems\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class WorkspaceInvitationController
{
    private const FIELDS = ['id', 'email', 'role', 'created_at', 'updated_at', 'accepted', 'responded_at'];

    public function invite(Request $request, string $slug): JsonResponse
    {
        return DB::transaction(function () use ($request, $slug): JsonResponse {
            $scope = WorkspaceAccess::resolve($request, true);
            $user = $scope->user;
            $workspace = $scope->workspace;
            abort_unless((int) $workspace->role === 20, 403);
            $external = $request->routeIs('external.*');
            $input = $external ? ['emails' => [$request->only('email', 'role')]] : $request->all();
            $validator = Validator::make($input, [
                'emails' => ['required', 'array', 'list', 'min:1'],
                'emails.*.email' => ['required', 'string', 'email:filter', 'max:255'],
                'emails.*.role' => ['sometimes', 'integer', Rule::in([5, 15, 20])],
            ]);
            if ($validator->fails()) {
                return response()->json($validator->errors(), 400);
            }
            $invites = [];
            foreach ($validator->validated()['emails'] as $invite) {
                $invites[mb_strtolower(trim($invite['email']))] = $invite['role'] ?? 5;
            }
            $memberExists = Workspaces::members($workspace->id)->whereIn('member_id',
                DB::table('users')->select('id')->whereIn('email', array_keys($invites)))->exists();
            if ($memberExists) {
                return response()->json(['error' => 'Some users are already member of workspace'], 400);
            }
            $smtp = Settings::read(['EMAIL_HOST' => config('instance.flags.EMAIL_HOST')])['EMAIL_HOST'];
            $links = [];
            foreach ($invites as $email => $role) {
                DB::table('workspace_member_invites')->where('workspace_id', $workspace->id)->where('email', $email)
                    ->where(fn ($q) => $q->whereNotNull('responded_at')->orWhere('expires_at','<=',now()))->whereNull('deleted_at')->update(['deleted_at' => now()->format('Y-m-d H:i:s.uP')]);
                $id = (string) Str::uuid();
                $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
                $created = DB::table('workspace_member_invites')->insertOrIgnore([
                    'id' => $id, 'workspace_id' => $workspace->id, 'email' => $email, 'role' => $role, 'accepted' => false,
                    'token' => $token, 'expires_at'=>\App\Workspaces\InvitationLifetime::forWorkspace($workspace->id), 'created_by_id' => $user->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($external && !$created) {
                    ProjectAccess::reject(['email' => ['Email already invited.']], 400);
                }
                if ($created && !$smtp) {
                    $query = http_build_query(['invitation_id' => $id, 'slug' => $slug], '', '&', PHP_QUERY_RFC3986);
                    $links[] = ['email' => $email, 'url' => rtrim(config('plane.web_url'), '/').'/workspace-invitations/?'.$query.'#token='.rawurlencode($token)];
                }
                if ($created && $smtp) {
                    DB::table('laravel_membership_deliveries')->insert(['id' => $id, 'kind' => 'workspace_invite',
                        'object_id' => $id, 'workspace_id' => $workspace->id, 'actor_id' => $user->id]);
                }
            }
            if ($external) {
                $record = DB::table('workspace_member_invites')->where('workspace_id', $workspace->id)->where('id', $id)->firstOrFail(self::FIELDS);
                $record->accepted = (bool) $record->accepted;
                if ($links) {
                    $record->invite_url = $links[0]['url'];
                }
                return response()->json($record, 201, ['Cache-Control' => 'private, no-store']);
            }
            return response()->json($smtp ? ['message' => 'Emails sent successfully'] : ['message' => 'Invitations created', 'invite_links' => $links],
                headers: ['Cache-Control' => 'private, no-store']);
        });
    }

    public function pending(Request $request, string $slug, MemberSession $session): JsonResponse|\Illuminate\Http\Response
    {
        return DB::transaction(function () use ($request, $slug, $session) {
            $revoke = $request->isMethod('DELETE');
            $user = $revoke ? $session->lockedUser() : $session->user();
            abort_unless($user, 401);
            $workspace = Workspaces::visibleTo($user)->where('w.slug', $slug);
            $workspace = ($revoke ? $workspace->lockForUpdate() : $workspace)->first();
            abort_unless($workspace && (int) $workspace->role === 20, 403);
            $pending = DB::table('workspace_member_invites')->where('workspace_id', $workspace->id)
                ->whereNull('deleted_at')->whereNull('responded_at');
            if ($revoke) {
                abort_unless($pending->where('id', $request->route('id'))->update(['deleted_at' => now()->format('Y-m-d H:i:s.uP'),
                    'updated_at' => now(), 'updated_by_id' => $user->id]), 404);
                return response()->noContent();
            }
            return response()->json($pending->orderByDesc('created_at')->get(['id', 'email', 'role', 'created_at']),
                headers: ['Cache-Control' => 'private, no-store']);
        }, 3);
    }

    public function external(Request $request): JsonResponse|\Illuminate\Http\Response
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceAccess::resolve($request, !$request->isMethodSafe());
            abort_unless((int) $scope->workspace->role === 20, 403);
            $rows = DB::table('workspace_member_invites')->where('workspace_id', $scope->workspace->id)->whereNull('deleted_at');
            $shape = static function (object $row): object {
                $row->accepted = (bool) $row->accepted;
                return $row;
            };
            $headers = ['Cache-Control' => 'private, no-store'];
            if (!$id = $request->route('id')) {
                return response()->json($rows->orderByDesc('created_at')->get(self::FIELDS)->map($shape), headers: $headers);
            }
            $rows->where('id', $id);
            $row = (clone $rows)->firstOrFail(self::FIELDS);
            if ($request->isMethodSafe()) {
                return response()->json($shape($row), headers: $headers);
            }
            if ($row->accepted || $row->responded_at !== null) {
                ProjectAccess::reject(['error' => 'Invite already responded', 'code' => $row->accepted ? 'INVITE_ALREADY_ACCEPTED' : 'INVITE_ALREADY_RESPONDED'], 400);
            }
            $audit = ['updated_at' => now(), 'updated_by_id' => $scope->user->id];
            if ($request->isMethod('DELETE')) {
                $rows->update(['deleted_at' => now()->format('Y-m-d H:i:s.uP')] + $audit);
                return response()->noContent();
            }
            if ($request->has('email') && ($request->isMethod('PATCH') || $request->input('email') !== $row->email)) {
                ProjectAccess::reject(['error' => 'Email cannot be updated after invite is created.', 'code' => 'EMAIL_CANNOT_BE_UPDATED'], 400);
            }
            $validator = Validator::make($request->all(), ['email' => $request->isMethod('PUT') ? 'required|email' : 'sometimes|email',
                'role' => 'sometimes|required|integer|in:5,15,20']);
            if ($validator->fails()) {
                ProjectAccess::reject($validator->errors()->toArray(), 400);
            }
            $rows->update($request->only('role') + $audit);
            return response()->json($shape($rows->firstOrFail(self::FIELDS)), headers: $headers);
        }, 3);
    }

    public function show(string $slug, string $id): JsonResponse
    {
        $row = DB::table('workspace_member_invites as i')->join('workspaces as w', 'w.id', '=', 'i.workspace_id')
            ->where('i.id', $id)->where('w.slug', $slug)->whereNull('i.deleted_at')->whereNull('w.deleted_at')
            ->first(['i.id', 'i.email', 'i.role', 'i.responded_at', 'i.accepted', 'i.created_at', 'i.expires_at', 'i.updated_at', 'i.created_by_id as created_by',
                'w.id as workspace_id', 'w.name', 'w.slug', 'w.logo', 'w.logo_asset_id']);
        abort_unless($row, 404);
        \App\Workspaces\InvitationLifetime::requireActive($row);
        $data = (array) $row;
        $data['accepted'] = (bool) $row->accepted;
        $data['workspace'] = ['id' => $row->workspace_id, 'name' => $row->name, 'slug' => $row->slug,
            'logo_url' => $row->logo_asset_id ? '/api/assets/v2/static/'.$row->logo_asset_id.'/' : $row->logo];
        unset($data['workspace_id'], $data['name'], $data['slug'], $data['logo'], $data['logo_asset_id']);
        return response()->json($data, headers: ['Cache-Control' => 'private, no-store']);
    }

    public function respond(Request $request, string $slug, string $id, MemberSession $session): JsonResponse
    {
        return DB::transaction(function () use ($request, $slug, $id, $session): JsonResponse {
            $user = $session->lockedUser();
            $workspace = DB::table('workspaces')->where('slug', $slug)->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($workspace, 404);
            $query = DB::table('workspace_member_invites')->where('id', $id)->where('workspace_id', $workspace->id)->whereNull('deleted_at');
            $invite = (clone $query)->lockForUpdate()->first();
            abort_unless($invite, 404);
            \App\Workspaces\InvitationLifetime::requireActive($invite);
            $token = $request->input('token');
            if (!is_string($token) || $token === '' || !hash_equals($invite->token, $token)) {
                return response()->json(['error' => 'You do not have permission to join the workspace'], 403);
            }
            if (!$user) {
                return response()->json(['error' => 'Authentication required to accept workspace invitation'], 401);
            }
            if (strcasecmp($user->email, $invite->email) !== 0) {
                return response()->json(['error' => 'You do not have permission to accept this invitation'], 403);
            }
            if ($invite->responded_at !== null) {
                return response()->json(['error' => 'You have already responded to the invitation request'], 400);
            }
            $accepted = $request->boolean('accepted');
            $now = now();
            $query->update(['accepted' => $accepted, 'responded_at' => $now, 'updated_at' => $now, 'updated_by_id' => $user->id,
                'deleted_at' => $now->format('Y-m-d H:i:s.uP')]);
            if (!$accepted) {
                return response()->json(['message' => 'Workspace Invitation was not accepted']);
            }
            $member = DB::table('workspace_members')->where('workspace_id', $workspace->id)->where('member_id', $user->id)->whereNull('deleted_at');
            if ((clone $member)->where('is_active', true)->exists()) {
                return response()->json(['message' => 'Workspace Invitation Accepted']);
            }
            if ($member->exists()) {
                $member->update(['role' => $invite->role, 'is_active' => true, 'updated_at' => $now, 'updated_by_id' => $user->id]);
            } else {
                Workspaces::addMember($workspace->id, $user->id, $invite->role, $user->id);
            }
            return response()->json(['message' => 'Workspace Invitation Accepted']);
        });
    }
}
