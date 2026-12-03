<?php

namespace App\Backtask;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

final class WikiMail
{
    private static function audience(object $page, bool $explicit): Builder
    {
        $query = DB::table('project_members as pm')->join('workspace_members as wm',function($join) {
            $join->on('wm.workspace_id','=','pm.workspace_id')->on('wm.member_id','=','pm.member_id');
        })->join('users as u','u.id','=','pm.member_id')->where('pm.project_id',$page->project_id)->where('pm.workspace_id',$page->workspace_id)
            ->where('wm.is_active',true)->where('pm.is_active',true)->where('u.is_active',true)->where('u.is_bot',false)
            ->whereNull('wm.deleted_at')->whereNull('pm.deleted_at')->whereIn('wm.role',[5,15,20])->whereIn('pm.role',[5,15,20]);
        if ($page->visibility==='private') {
            $query->where('u.id',$page->created_by);
        }
        if (!$explicit) {
            $query->join('backtask_wiki_preferences as wp',fn($join)=>$join->on('wp.user_id','=','u.id')->where('wp.page_id',$page->id))
                ->where('wp.watching',true);
        }
        return $query;
    }

    public static function queue(WikiScope $scope,object $page,bool $explicit): void
    {
        foreach (self::audience($page,$explicit)->where('u.id','<>',$scope->access->actor)->distinct()->pluck('u.id') as $user) {
            $id=(string)Str::uuid();
            DB::table('backtask_wiki_deliveries')->insert(['id'=>$id,'page_id'=>$page->id,'user_id'=>$user,
                'version'=>$page->version,'state'=>'queued','explicit'=>$explicit]);
            Queue::connection('database')->pushOn('membership-mail',new SendWikiMail($id));
        }
    }

    public static function message(object $receipt): ?array
    {
        $page=DB::table('backtask_wiki_pages as page')->join('projects as p','p.id','=','page.project_id')->join('workspaces as w','w.id','=','page.workspace_id')
            ->whereColumn('p.workspace_id','w.id')->where('page.id',$receipt->page_id)->whereNull('page.deleted_at')
            ->whereNull('p.archived_at')->whereNull('p.deleted_at')->whereNull('w.deleted_at')->first(['page.*','w.slug']);
        if (!$page || !WorkspaceMode::enabled($page->workspace_id)) {
            return null;
        }
        $email=self::audience($page,(bool)$receipt->explicit)->where('u.id',$receipt->user_id)->value('u.email');
        if (!$email) {
            return null;
        }
        $url=rtrim(config('membership_mail.origin'),'/').'/'.rawurlencode($page->slug).'/projects/'.$page->project_id.'/wiki/'.$page->id.'/';
        return ['to'=>$email,'subject'=>'Wiki が'.($receipt->version==1?'作成':'更新').'されました','title'=>$page->title,'url'=>$url];
    }
}
