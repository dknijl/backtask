<?php

namespace App\Backtask;

use App\Workspaces\Projects;
use Illuminate\Support\Facades\DB;

final class TeamMembership
{
    /** A direct project admission supersedes group ownership of the same membership. */
    public static function keepDirect(string $membership): void
    {
        DB::table('backtask_team_grants')->where('membership_id',$membership)->delete();
    }

    public static function grant(string $workspace, string $project, string $member, int $workspaceRole, string $actor): void
    {
        $rows = DB::table('project_members')->where('workspace_id',$workspace)->where('project_id',$project)->where('member_id',$member)->whereNull('deleted_at');
        // An explicit project removal leaves an inactive row. A group update must respect that decision.
        if ($rows->exists()) return;
        $role = $workspaceRole === 5 ? 5 : 15;
        Projects::addMember($workspace,$project,$member,$role,$actor);
        DB::table('backtask_team_grants')->insert(['membership_id'=>$rows->value('id'),'role'=>$role]);
    }

    public static function release(string $workspace, string $project, string $member, string $actor): void
    {
        $other = DB::table('backtask_teams as t')->join('backtask_team_projects as p','p.team_id','=','t.id')
            ->join('backtask_team_members as m','m.team_id','=','t.id')->where('t.workspace_id',$workspace)
            ->where('p.project_id',$project)->where('m.member_id',$member)->exists();
        if ($other) return;
        $row = DB::table('project_members as m')->join('backtask_team_grants as g','g.membership_id','=','m.id')
            ->where('m.workspace_id',$workspace)->where('m.project_id',$project)->where('m.member_id',$member)->whereNull('m.deleted_at')
            ->select('m.id','m.is_active','m.role','g.role as team_role')->first();
        if (!$row) return;
        if ($row->is_active && $row->role === $row->team_role) {
            // The schema identifies past admissions by (project, member, deletion time).
            // Workspace writers hold the workspace lock while allocating this timestamp.
            $history = DB::table('project_members')->where('project_id', $project)->where('member_id', $member);
            $time = now('UTC');
            while ((clone $history)->where('deleted_at', $time->format('Y-m-d H:i:s.uP'))->exists()) {
                $time = $time->addMicrosecond();
            }
            $stamp = $time->format('Y-m-d H:i:s.uP');
            DB::table('project_members')->where('id',$row->id)->update(['is_active'=>false,'deleted_at'=>$stamp,'updated_at'=>$stamp,'updated_by_id'=>$actor]);
        }
        self::keepDirect($row->id);
    }
}
