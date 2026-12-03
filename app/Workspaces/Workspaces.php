<?php

namespace App\Workspaces;

use App\Auth\PlaneUser;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Workspaces
{
    public const RESERVED = [
        '404', 'accounts', 'api', 'create-workspace', 'god-mode', 'installations', 'invitations', 'onboarding', 'profile',
        'spaces', 'workspace-invitations', 'password', 'flags', 'monitor', 'monitoring', 'ingest', 'plane-pro', 'plane-ultimate',
        'enterprise', 'plane-enterprise', 'disco', 'silo', 'chat', 'calendar', 'drive', 'channels', 'upgrade', 'billing',
        'sign-in', 'sign-up', 'signin', 'signup', 'config', 'live', 'admin', 'm', 'import', 'importers', 'integrations',
        'integration', 'configuration', 'initiatives', 'initiative', 'workflow', 'workflows', 'epics', 'epic', 'story',
        'mobile', 'dashboard', 'desktop', 'onload', 'real-time', 'one', 'pages', 'business', 'pro', 'settings',
        'license', 'licenses', 'instances', 'instance', 'auth', 'build', 'storage', 'health',
    ];

    public static function members(string $workspaceId): Builder
    {
        return DB::table('workspace_members')->where('workspace_members.workspace_id', $workspaceId)
            ->whereNull('workspace_members.deleted_at')->where('workspace_members.is_active', true)->whereIn('workspace_members.role', [5, 15, 20]);
    }

    public static function visibleTo(PlaneUser $user): Builder
    {
        return DB::table('workspaces as w')->join('workspace_members as membership', 'membership.workspace_id', '=', 'w.id')
            ->whereNull('w.deleted_at')->whereNull('membership.deleted_at')->where('membership.is_active', true)
            ->whereIn('membership.role', [5, 15, 20])->where('membership.member_id', $user->id)->select('w.*', 'membership.role')
            ->selectSub(DB::table('workspace_members as m')->join('users as u', 'u.id', '=', 'm.member_id')
                ->whereColumn('m.workspace_id', 'w.id')->whereNull('m.deleted_at')->where('m.is_active', true)
                ->where('u.is_bot', false)->selectRaw('count(*)'), 'total_members');
    }

    public static function homeWorkspace(PlaneUser $user, ?string $lastId): ?object
    {
        $query = self::visibleTo($user);
        if ($lastId) {
            $query->orderByRaw('case when w.id = ? then 0 else 1 end', [$lastId]);
        }
        return $query->orderBy('w.created_at')->orderBy('w.id')->first();
    }

    /** Caller owns the transaction and dispatches the seed for Web-created workspaces. */
    public static function create(PlaneUser $owner, array $input): object
    {
        $id = (string) Str::uuid();
        $now = now();
        $audit = ['created_at' => $now, 'updated_at' => $now, 'created_by_id' => $owner->id];
        DB::table('workspaces')->insert($audit + [
            'id' => $id, 'owner_id' => $owner->id, 'name' => $input['name'], 'slug' => $input['slug'],
            'timezone' => $input['timezone'] ?? 'UTC', 'background_color' => $input['background_color'] ?? '#'.bin2hex(random_bytes(3)),
            'organization_size' => $input['organization_size'] ?? null,
        ]);
        self::addMember($id, $owner->id, 20, $owner->id, $input['company_role'] ?? '');
        return self::visibleTo($owner)->where('w.id', $id)->first();
    }

    public static function addMember(string $workspaceId, string $memberId, int $role, string $actorId, string $companyRole = ''): void
    {
        \App\Backtask\WorkspacePreferences::firstMembership($workspaceId,$memberId);
        $props = json_encode(MembershipDefaults::properties());
        DB::table('workspace_members')->insert(['created_by_id' => $actorId, 'created_at' => now(), 'updated_at' => now()] + [
            'id' => (string) Str::uuid(), 'workspace_id' => $workspaceId, 'member_id' => $memberId, 'role' => $role,
            'company_role' => $companyRole, 'is_active' => true, 'view_props' => $props, 'default_props' => $props,
            'issue_props' => json_encode(array_fill_keys(['subscribed', 'assigned', 'created', 'all_issues'], true)),
            'getting_started_checklist' => '{}', 'tips' => '{}', 'explored_features' => '{}',
        ]);
    }

    public static function resource(object $row): array
    {
        $data = (array) $row;
        foreach (['owner', 'logo_asset', 'created_by', 'updated_by'] as $field) {
            $data[$field] = $data[$field.'_id'];
            unset($data[$field.'_id']);
        }
        $data['logo_url'] = $row->logo_asset_id ? '/api/assets/v2/static/'.$row->logo_asset_id.'/' : $row->logo;
        return $data;
    }
}
