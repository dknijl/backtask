<?php

namespace App\Workspaces;

use App\Auth\PlaneUser;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Projects
{
    public static function visibleTo(object $workspace, PlaneUser $user): Builder
    {
        $query = DB::table('projects as p')->where('p.workspace_id', $workspace->id)->whereNull('p.deleted_at')
            ->leftJoin('project_members as pm', function (JoinClause $join) use ($user): void {
                $join->on('pm.project_id', '=', 'p.id')->on('pm.workspace_id', '=', 'p.workspace_id')
                    ->where('pm.member_id', $user->id)->whereIn('pm.role', [5, 15, 20])->where('pm.is_active', true)->whereNull('pm.deleted_at');
            })->select('p.*', 'pm.role as member_role');
        if ($workspace->role < 15) {
            $query->whereNotNull('pm.id');
        } elseif ($workspace->role < 20) {
            $query->where(fn ($visibility) => $visibility->whereNotNull('pm.id')->orWhere('p.network', 2));
        }
        return $query;
    }

    /** Insert the project and its initial relations in the caller's transaction. */
    public static function create(object $workspace, string $actorId, array $input): string
    {
        $id = (string) Str::uuid();
        $now = now();
        $audit = ['created_at' => $now, 'updated_at' => $now, 'created_by_id' => $actorId, 'workspace_id' => $workspace->id];
        DB::table('projects')->insert($audit + ['id' => $id] + $input + [
            'description' => '', 'network' => 2, 'logo_props' => '{}', 'timezone' => $workspace->timezone,
            'page_view' => true, 'archive_in' => 0, 'close_in' => 0,
        ] + array_fill_keys(ProjectInput::FLAGS, false));
        DB::table('project_identifiers')->insert($audit + ['project_id' => $id, 'name' => $input['identifier']]);
        foreach (array_unique(array_filter([$actorId, $input['project_lead_id'] ?? null])) as $member) {
            self::addMember($workspace->id, $id, $member, 20, $actorId);
        }
        $states = [
            ['未対応', 'backlog', '#60646C'], ['未着手', 'unstarted', '#60646C'],
            ['進行中', 'started', '#F59E0B'], ['完了', 'completed', '#46A758'],
            ['中止', 'cancelled', '#9AA4BC'], ['受付', 'triage', '#4E5355'],
        ];
        $rows = [];
        foreach ($states as $i => [$name, $group, $color]) {
            $rows[] = $audit + ['id' => (string) Str::uuid(), 'project_id' => $id, 'name' => $name, 'group' => $group,
                'color' => $color, 'default' => $i === 0, 'sequence' => 15000 + $i * 10000, 'is_triage' => false,
                'slug' => '', 'description' => ''];
        }
        DB::table('states')->insert($rows);
        if ($input['intake_view'] ?? false) {
            self::ensureIntake($workspace->id, $id, $input['name'], $actorId);
        }
        return $id;
    }

    /** All legacy Project CASCADE children have their own workspace and soft-deletion columns. */
    public static function retireChildren(string $workspace, string $project, string $deletedAt): void
    {
        $scope = ['workspace_id' => $workspace, 'project_id' => $project];
        $labels = DB::table('labels')->where($scope)->select('id');
        DB::table('page_labels')->where('workspace_id', $workspace)->whereIn('label_id', $labels)
            ->whereNull('deleted_at')->update(['deleted_at' => $deletedAt]);
        $tables = [
            'comment_reactions', 'cycle_issues', 'cycle_user_properties', 'cycles', 'deploy_boards', 'description_versions', 'descriptions',
            'draft_issue_assignees', 'draft_issue_cycles', 'draft_issue_labels', 'draft_issue_modules', 'draft_issues', 'estimate_points',
            'estimates', 'file_assets', 'github_comment_syncs', 'github_issue_syncs', 'github_repositories', 'github_repository_syncs',
            'importers', 'intake_issues', 'intakes', 'issue_activities', 'issue_assignees', 'issue_attachments', 'issue_blockers', 'issue_comments',
            'issue_description_versions', 'issue_labels', 'issue_links', 'issue_mentions', 'issue_reactions', 'issue_relations', 'issue_sequences',
            'issue_subscribers', 'issue_versions', 'issue_views', 'issue_votes', 'issues', 'labels', 'module_issues', 'module_links', 'module_members',
            'module_user_properties', 'modules', 'notifications', 'project_deploy_boards', 'project_identifiers', 'project_issue_types',
            'project_member_invites', 'project_members', 'project_pages', 'project_public_members', 'project_user_properties', 'project_webhooks',
            'slack_project_syncs', 'states', 'user_favorites', 'user_notification_preferences', 'user_recent_visits', 'workspace_user_links',
        ];
        foreach ($tables as $table) {
            DB::table($table)->where($scope)->whereNull('deleted_at')->update(['deleted_at' => $deletedAt]);
        }
    }

    public static function retimeIntakeSnoozes(string $workspace, string $project, string $oldTimezone, string $timezone): void
    {
        $open = DB::table('intake_issues')->where('workspace_id', $workspace)->where('project_id', $project)
            ->whereNull('deleted_at')->where('status', 0)->whereNotNull('snoozed_till');
        $utc = new \DateTimeZone('UTC');
        $old = new \DateTimeZone($oldTimezone);
        $next = new \DateTimeZone($timezone);
        foreach ((clone $open)->orderBy('id')->lockForUpdate()->get(['id', 'snoozed_till']) as $row) {
            $day = (new \DateTimeImmutable($row->snoozed_till, $utc))->setTimezone($old)->format('Y-m-d');
            $midnight = (new \DateTimeImmutable($day, $next))->setTimezone($utc);
            (clone $open)->where('id', $row->id)->update(['snoozed_till' => $midnight->format('Y-m-d H:i:s.uP')]);
        }
    }

    public static function ensureIntake(string $workspace, string $project, string $name, string $actor): void
    {
        $scope = ['project_id' => $project, 'workspace_id' => $workspace];
        if (!DB::table('states')->where($scope)->where('group', 'triage')->whereNull('deleted_at')->exists()) {
            DB::table('states')->insert($scope + ['id'=>(string) Str::uuid(),'name'=>'受付','slug'=>'受付','description'=>'',
                'group'=>'triage','default'=>false,'is_triage'=>false,'color'=>'#4E5355','sequence'=>65000,
                'created_by_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
        }
        $rows = DB::table('intakes')->where('project_id', $project)->where('workspace_id', $workspace)->whereNull('deleted_at');
        if (!(clone $rows)->where('is_default', true)->exists()) {
            $name .= ' Intake';
            $existing = (clone $rows)->where('name', $name)->first();
            if ($existing) {
                $rows->where('id', $existing->id)->update(['is_default' => true, 'updated_at' => now(), 'updated_by_id' => $actor]);
                return;
            }
            DB::table('intakes')->insert(['id' => (string) Str::uuid(), 'workspace_id' => $workspace, 'project_id' => $project,
                'name' => $name, 'is_default' => true, 'description' => '', 'logo_props' => '{}', 'view_props' => '{}',
                'created_by_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public static function compatibleMemberRole(int $workspaceRole, int $projectRole): bool
    {
        return match ($workspaceRole) {
            5 => $projectRole === 5,
            15 => in_array($projectRole, [5,15,20], true),
            20 => $projectRole === 20,
            default => false,
        };
    }

    public static function hasOtherAdmin(string $workspace, string $project, string $membership): bool
    {
        return DB::table('project_members as m')->join('workspace_members as w', function ($join) {
            $join->on('w.member_id','=','m.member_id')->on('w.workspace_id','=','m.workspace_id');
        })->join('users as u','u.id','=','m.member_id')
            ->where('m.workspace_id',$workspace)->where('m.project_id',$project)->where('m.id','!=',$membership)
            ->where('m.role',20)->where('m.is_active',true)->whereNull('m.deleted_at')->where('w.role','>=',15)
            ->where('w.is_active',true)->whereNull('w.deleted_at')->where('u.is_bot',false)->where('u.is_active',true)->exists();
    }

    public static function addMember(string $workspaceId, string $projectId, string $memberId, int $role, ?string $actorId): void
    {
        $now = now();
        $props = MembershipDefaults::properties();
        unset($props['display_properties']);
        self::ensureMemberProperties($workspaceId, $projectId, $memberId, $actorId);
        DB::table('project_members')->insert([
            'workspace_id'=>$workspaceId, 'project_id'=>$projectId, 'created_by_id'=>$actorId, 'created_at'=>$now, 'updated_at'=>$now,
            'preferences'=>MembershipDefaults::projectPreferences(), 'id'=>(string) Str::uuid(), 'member_id'=>$memberId, 'role'=>$role,
            'is_active'=>true, 'view_props'=>json_encode($props), 'default_props'=>json_encode($props), 'sort_order'=>65535,
        ]);
    }

    public static function ensureMemberProperties(string $workspaceId, string $projectId, string $memberId, ?string $actorId): void
    {
        $properties = DB::table('project_user_properties')->where('workspace_id',$workspaceId)->where('user_id',$memberId)->whereNull('deleted_at');
        if ((clone $properties)->where('project_id',$projectId)->exists()) return;
        $props = MembershipDefaults::properties();
        $minOrder = $properties->min('sort_order');
        $now = now();
        DB::table('project_user_properties')->insert([
            'workspace_id'=>$workspaceId, 'project_id'=>$projectId, 'created_by_id'=>$actorId, 'created_at'=>$now, 'updated_at'=>$now,
            'preferences'=>MembershipDefaults::projectPreferences(), 'id'=>(string) Str::uuid(), 'user_id'=>$memberId,
            'filters'=>json_encode($props['filters']), 'display_properties'=>json_encode($props['display_properties']),
            'display_filters'=>json_encode($props['display_filters']), 'sort_order'=>$minOrder === null ? 65535 : $minOrder-10000, 'rich_filters'=>'{}',
        ]);
    }

    public static function serialized(object $project): array
    {
        $data = (array) $project;
        foreach (['description_text', 'description_html', 'icon_prop', 'logo_props'] as $key) {
            $data[$key] = $data[$key] === null ? null : json_decode($data[$key], flags: JSON_THROW_ON_ERROR);
        }
        foreach (['created_at', 'updated_at', 'deleted_at', 'archived_at'] as $key) {
            if ($data[$key] !== null) {
                $time = (new \DateTimeImmutable($data[$key]))->setTimezone(new \DateTimeZone('UTC'));
                $data[$key] = $time->format($time->format('u') === '000000' ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d\TH:i:s.u\Z');
            }
        }
        $data['cover_image_url'] = $project->cover_image_asset_id
            ? '/api/assets/v2/static/'.$project->cover_image_asset_id.'/' : ($project->cover_image ?: null);
        foreach (['created_by','updated_by','workspace','default_assignee','project_lead','cover_image_asset','estimate','default_state'] as $key) {
            $data[$key] = $data[$key.'_id'];
            unset($data[$key.'_id']);
        }
        foreach (ProjectInput::FLAGS as $flag) {
            $data[$flag] = (bool) $data[$flag];
        }
        return $data;
    }
}
