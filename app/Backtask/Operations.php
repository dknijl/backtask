<?php

namespace App\Backtask;

use App\Personal\WorkspaceData;
use App\Workspaces\WorkspaceAccess;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class Operations
{
    public static function scope(Request $request,bool $admin=false,bool $lock=false): WorkspaceAccess
    {
        $scope = WorkspaceAccess::resolve($request,$lock);
        abort_unless(WorkspaceMode::enabled($scope->workspace->id),404);
        abort_if($admin && $scope->workspace->role !== 20,403);
        return $scope;
    }

    public static function acceptsDigest(string $workspace): bool
    {
        if (config('plane.runtime') !== 'native' || !WorkspaceMode::enabled($workspace)) return true;
        return DB::table('backtask_workspace_policies')->where('workspace_id',$workspace)->value('digest_enabled') ?? true;
    }

    public function policy(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $write = $request->isMethod('PATCH');
            $workspace = self::scope($request,$write,$write)->workspace->id;
            if ($write) {
                $in=$request->validate(['digest_enabled'=>'required|boolean','workdays'=>'required|array|list|min:1|max:7','workdays.*'=>'integer|between:0,6|distinct',
                    'holidays'=>'present|array|list|max:730','holidays.*'=>'date_format:Y-m-d|distinct']);
                DB::table('backtask_workspace_policies')->upsert([['workspace_id'=>$workspace,'digest_enabled'=>$request->boolean('digest_enabled'),
                    'workdays'=>json_encode(array_map('intval',$in['workdays'])),'holidays'=>json_encode($in['holidays'])]],'workspace_id',['digest_enabled','workdays','holidays']);
            }
            $p=DB::table('backtask_workspace_policies')->where('workspace_id',$workspace)->first();
            return response()->json(['digest_enabled'=>(bool)($p->digest_enabled??true),'workdays'=>json_decode($p->workdays??'[1,2,3,4,5]'),'holidays'=>json_decode($p->holidays??'[]')]);
        },3);
    }

    public function announcements(Request $request): Response
    {
        $all=$request->boolean('manage');
        $workspace=self::scope($request,$all)->workspace->id;
        $query=DB::table('backtask_notices')->where('workspace_id',$workspace);
        if (!$all) $query->where('published',true)->where(fn($q)=>$q->whereNull('starts_at')->orWhere('starts_at','<=',now()))
            ->where(fn($q)=>$q->whereNull('ends_at')->orWhere('ends_at','>',now()));
        $rows=$query->orderByDesc('created_at')->orderBy('id')->get(['id','title','body','published','starts_at','ends_at']);
        foreach ($rows as $item) foreach (['starts_at','ends_at'] as $field) if ($item->$field) $item->$field=CarbonImmutable::parse($item->$field,'UTC')->utc()->toISOString();
        return response()->json($rows,headers:['Cache-Control'=>'private, no-store']);
    }

    public function saveNotice(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $workspace=self::scope($request,true,true)->workspace->id;
            $id=$request->route('notice');
            $rows=DB::table('backtask_notices')->where('workspace_id',$workspace);
            if ($id) abort_unless($rows->where('id',$id)->exists(),404);
            if ($request->isMethod('DELETE')) { $rows->delete();return response()->noContent(); }
            $data=$request->validate(['title'=>'required|string|max:180','body'=>'required|string|max:10000','published'=>'required|boolean',
                'starts_at'=>'nullable|date','ends_at'=>'nullable|date']);
            $start=!empty($data['starts_at'])?CarbonImmutable::parse($data['starts_at'])->utc():null;
            $end=!empty($data['ends_at'])?CarbonImmutable::parse($data['ends_at'])->utc():null;
            abort_if($start && $end && $end <= $start,422,'End must follow start.');
            $values=['title'=>$data['title'],'body'=>$data['body'],'published'=>$request->boolean('published'),'starts_at'=>$start,'ends_at'=>$end,'updated_at'=>now()];
            if ($id) $rows->update($values);
            else { $id=(string) Str::uuid();$rows->insert($values + ['id'=>$id,'workspace_id'=>$workspace,'created_at'=>now()]); }
            return response()->json(['id'=>$id],$request->isMethod('POST')?201:200);
        },3);
    }

    public function audit(Request $request): Response
    {
        $scope=self::scope($request,true);
        $data=$request->validate(['actor'=>'nullable|uuid','action'=>'nullable|string|max:180','from'=>'nullable|date','to'=>'nullable|date',
            'result'=>'nullable|in:success,failure','page'=>'nullable|integer|min:1','format'=>'nullable|in:csv']);
        $projects=(new WorkspaceData($scope->workspace,$scope->user->id))->projects()->select('p.id');
        $events=DB::table('backtask_audit_events as e')->join('users as u','u.id','=','e.actor_id')->where('e.workspace_id',$scope->workspace->id)
            ->where(fn($q)=>$q->whereNull('e.project_id')->orWhereIn('e.project_id',$projects))
            ->when($data['actor']??null,fn($q,$v)=>$q->where('e.actor_id',$v))
            ->when($data['action']??null,fn($q,$v)=>$q->where('e.action',$v))
            ->when($data['from']??null,fn($q,$v)=>$q->where('e.created_at','>=',CarbonImmutable::parse($v)->utc()))
            ->when($data['to']??null,fn($q,$v)=>$q->where('e.created_at','<',CarbonImmutable::parse($v)->utc()))
            ->when($data['result']??null,fn($q,$v)=>$q->where('e.status',$v==='success'?'<':'>=',400))
            ->orderByDesc('e.created_at')->orderByDesc('e.id')->select('e.id','e.actor_id','u.display_name as actor','e.action','e.target_id','e.status','e.created_at');
        if (($data['format']??'')==='csv') {
            return response()->streamDownload(function () use ($events) {
                $out=fopen('php://output','wb');
                fputcsv($out,['time','actor_id','actor','action','target','status'],escape:'');
                foreach ($events->cursor() as $e) {
                    $actor=preg_match('/^\s*[=+@\-]/u',$e->actor)?"'".$e->actor:$e->actor;
                    fputcsv($out,[$e->created_at,$e->actor_id,$actor,$e->action,$e->target_id,$e->status],escape:'');
                }
                fclose($out);
            },'workspace-audit.csv',['Content-Type'=>'text/csv; charset=utf-8','Cache-Control'=>'private, no-store']);
        }
        return response()->json($events->paginate(50));
    }

    public function storage(Request $request): Response
    {
        $scope=self::scope($request,true);
        $ws=$scope->workspace->id;
        $domain=new WorkspaceData($scope->workspace,$scope->user->id);
        $projects=$domain->projects()->select('p.id');
        $wiki=DB::table('backtask_wiki_pages as p')->where('p.workspace_id',$ws)->whereIn('p.project_id',$projects)->whereNull('p.deleted_at')
            ->where(fn($q)=>$q->where('visibility','project')->orWhere('created_by',$scope->user->id))->select('p.id');
        $totals=[
            'files'=>(int) DB::table('backtask_shared_files')->whereIn('project_id',$projects)->sum('size'),
            'wiki'=>(int) DB::table('backtask_wiki_attachments')->whereIn('page_id',$wiki)->whereNull('deleted_at')->sum('size'),
            'issues'=>(int) DB::table('file_assets')->where('workspace_id',$ws)->where('entity_type','ISSUE_ATTACHMENT')->where('is_uploaded',true)->where('is_deleted',false)
                ->whereNull('deleted_at')->whereIn('issue_id',$domain->issues()->select('i.id'))->sum('size'),
        ];
        $imports=DB::table('backtask_wiki_imports')->whereIn('page_id',$wiki)->groupBy('source')->orderBy('source')->selectRaw('source, count(*) AS imported')->get();
        return response()->json(['bytes'=>$totals,'total'=>array_sum($totals),'wiki_imports'=>$imports,'database'=>DB::connection()->getDriverName(),
            'asset_storage'=>config('filesystems.disks.assets.driver')],headers:['Cache-Control'=>'private, no-store']);
    }
}
