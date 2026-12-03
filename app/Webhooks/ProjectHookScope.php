<?php

namespace App\Webhooks;

use App\Backtask\WorkspaceMode;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ProjectHookScope
{
    public const VERSION='backtask-project-v1';

    public static function subscriptions(string $workspace,string $project): Builder
    {
        return DB::table('webhooks')->where('workspace_id',$workspace)->where('is_active',true)->whereNull('deleted_at')
            ->where(function ($hooks) use ($workspace,$project) {
                $hooks->where('version','!=',self::VERSION)->orWhereIn('id',self::authorizedLinks()
                    ->where('pw.workspace_id',$workspace)->where('pw.project_id',$project)->select('pw.webhook_id'));
            });
    }

    private static function authorizedLinks(): Builder
    {
        return DB::table('project_webhooks as pw')->whereNotIn('pw.workspace_id',WorkspaceMode::optedOutWorkspaceIds())
            ->join('projects as p','p.id','=','pw.project_id')->join('workspaces as w','w.id','=','pw.workspace_id')
            ->join('project_members as pm',function ($j) { $j->on('pm.project_id','=','p.id')->on('pm.member_id','=','pw.created_by_id')->on('pm.workspace_id','=','w.id'); })
            ->join('workspace_members as wm',function ($j) { $j->on('wm.workspace_id','=','w.id')->on('wm.member_id','=','pw.created_by_id'); })
            ->join('users as u','u.id','=','pw.created_by_id')
            ->whereColumn('p.workspace_id','pw.workspace_id')->whereNull('pw.deleted_at')
            ->whereNull('w.deleted_at')->whereNull('p.deleted_at')->whereNull('p.archived_at')->whereNull('wm.deleted_at')->whereNull('pm.deleted_at')
            ->where('pm.is_active',true)->where('wm.is_active',true)->where('u.is_active',true)
            ->whereIn('wm.role',[15,20])->where(fn($q)=>$q->where('pm.role',20)->orWhere('wm.role',20));
    }

    public static function canDeliver(object $hook): bool
    {
        return $hook->version!==self::VERSION || self::authorizedLinks()->where('pw.webhook_id',$hook->id)
            ->where('pw.workspace_id',$hook->workspace_id)->exists();
    }
}
