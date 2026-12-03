<?php

namespace App\Backtask;

use App\Personal\WorkspaceData;
use App\Workspaces\WorkspaceAccess;
use App\Workspaces\Workspaces;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class WorkspaceLibrary
{
    public const SECTIONS = ['search','recent','favorites','watching','gantt'];
    private const KINDS = ['project','issue','wiki','page','file'];

    public function __invoke(Request $request): JsonResponse
    {
        $access=WorkspaceAccess::resolve($request);
        $scope=new WorkspaceData($access->workspace,$access->user->id);
        abort_unless(WorkspaceMode::enabled($scope->workspace->id),404);
        $section=$request->route('section');
        $input=$request->validate(['q'=>'nullable|string|max:255','kind'=>'nullable|in:project,issue,wiki,page,file','project'=>'nullable|uuid',
            'page'=>'integer|min:1|max:1000000','per_page'=>'integer|min:1|max:100']);
        $kinds=match($section) {
            'gantt'=>['issue'], 'watching'=>['wiki','issue'], 'favorites','recent'=>['project','issue','wiki','page'], default=>self::KINDS,
        };
        if ($kind=$input['kind']??null) $kinds=array_values(array_intersect($kinds,[$kind]));
        $projectQuery = $scope->projects();
        if ($section === 'gantt') $this->withFeature($projectQuery, 'gantt');
        if ($project=$input['project']??null) abort_unless((clone $projectQuery)->where('p.id',$project)->exists(),404);
        $term=trim($input['q']??'');
        $queries=[];
        foreach ($kinds as $type) {
            if ($type==='file') {
                $queries[]=\App\AttachmentSearch\VisibleFiles::entries($scope,$project??null,$term);
            } else {
                $targets=$this->targets($scope,$type,$section)->when($project,fn($query)=>$query->where('p.id',$project));
                $queries[]=$term==='' ? $targets : $this->matching($targets,$term);
            }
        }
        $projects=$projectQuery->orderBy('p.name')->get(['p.id','p.name','p.identifier']);
        $workspaces=Workspaces::visibleTo($access->user)->whereNotIn('w.id',WorkspaceMode::optedOutWorkspaceIds())->orderBy('w.name')->get(['w.slug','w.name']);
        if (!$queries) return response()->json(['may_star'=>$scope->workspace->role>=15,'total'=>0,'page'=>1,'pages'=>0,'results'=>[],'projects'=>$projects,'workspaces'=>$workspaces]);
        $union=array_shift($queries);
        foreach ($queries as $q) $union->unionAll($q);
        $query=DB::query()->fromSub($union,'entry');
        $size=(int)($input['per_page']??25);
        $total=(clone $query)->count();
        $pages=(int)ceil($total/$size);
        $page=min((int)($input['page']??1),max(1,$pages));
        $rows=$query->when($section==='gantt',fn($q)=>$q->orderByRaw('COALESCE(start_date,target_date) ASC NULLS LAST'))
            ->orderByDesc('activity_at')->orderBy('id')->orderBy('project_id')->forPage($page,$size)->get()
            ->map(fn($row)=>$this->resource($scope,$row,$term??''));
        return response()->json(['may_star'=>$scope->workspace->role>=15,'total'=>$total,'page'=>$page,'pages'=>$pages,'results'=>$rows,'projects'=>$projects,'workspaces'=>$workspaces],headers:['Cache-Control'=>'private, no-store']);
    }

    private function matching(Builder $targets, string $term): Builder
    {
        $pattern='%'.strtr(IssueSearch::normalize($term), ['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        return DB::query()->fromSub($targets,'entry')->where(function($matches) use($pattern,$term) {
            foreach (['title','body'] as $col) $matches->orWhereRaw(IssueSearch::normalizedColumn($col)." LIKE ? ESCAPE '!'",[$pattern]);
            if (preg_match('/^(.+)-(\d+)$/u',$term,$m)) $matches->orWhere(fn($q)=>$q->where('kind','issue')->whereRaw('lower(identifier)=?',[mb_strtolower($m[1])])->where('number',(int)$m[2]));
        });
    }

    /** User-specific visits, stars and subscriptions must join targets after membership and visibility checks. */
    private function targets(WorkspaceData $scope,string $kind,string $section): Builder
    {
        $q=match ($kind) { 'issue' => $scope->issues(), 'page' => $scope->pages(), default => $scope->projects() };
        if ($section === 'gantt') $this->withFeature($q, 'gantt');
        $alias=match($kind){'project'=>'p','issue'=>'i',default=>'e'};
        if ($kind==='wiki') {
            $q->join('backtask_wiki_pages as e',fn($j)=>$j->on('e.project_id','=','p.id')->on('e.workspace_id','=','p.workspace_id'))
                ->whereNull('e.deleted_at')->where(fn($v)=>$v->where('e.visibility','project')->orWhere('e.created_by',$scope->actor))
                ->leftJoin('backtask_wiki_preferences as pref',fn($j)=>$j->on('pref.page_id','=','e.id')->where('pref.user_id',$scope->actor));
        }

        if ($kind==='issue') {
            $q->leftJoin('issue_subscribers as sub',fn($j)=>$j->on('sub.issue_id','=','i.id')->on('sub.project_id','=','p.id')
                ->on('sub.workspace_id','=','p.workspace_id')->where('sub.subscriber_id',$scope->actor)->whereNull('sub.deleted_at'));
        }
        if ($section==='watching' && $kind==='issue') $q->leftJoin('backtask_watch_notes as note','note.subscription_id','=','sub.id');
        $id=$alias.'.id';
        $visit=$kind==='wiki'?'pref.visited_at':'visit.visited_at';
        if ($section==='recent' && $kind!=='wiki') {
            $q->join('user_recent_visits as visit',fn($j)=>$j->on('visit.entity_identifier','=',$id)->on('visit.project_id','=','p.id')
                ->on('visit.workspace_id','=','p.workspace_id')->where('visit.entity_name',$kind)->where('visit.user_id',$scope->actor)->whereNull('visit.deleted_at'));
        }
        $supportsStar=in_array($kind,['issue','page','project'],true);
        if ($supportsStar) $q->leftJoin('user_favorites as fav',fn($j)=>$j->on('fav.entity_identifier','=',$id)
            ->on('fav.project_id','=','p.id')->on('fav.workspace_id','=','p.workspace_id')->where('fav.user_id',$scope->actor)->where('fav.entity_type',$kind)->whereNull('fav.deleted_at'));
        $title=$alias.'.'.($kind==='wiki'?'title':'name');
        $body=match($kind){'wiki'=>'e.body','issue'=>'i.description_stripped','page'=>'e.description_stripped',default=>"''"};
        $stamp=$section==='recent'?$visit:$alias.'.updated_at';
        $favorite=$supportsStar?'fav.id':($kind==='wiki'?'case when pref.starred then e.id end':'cast(null as uuid)');
        $watch=match($kind){'wiki'=>'case when pref.watching then 1 else 0 end','issue'=>'case when sub.id is null then 0 else 1 end',default=>'0'};
        $q->selectRaw("$id as id, cast(? as text) as kind, $title as title, $body as body, $stamp as activity_at,
            p.id as project_id, p.name as project_name, p.identifier as identifier, $favorite as favorite_id, $watch as watching",[$kind]);
        if ($kind==='issue') {
            $q->addSelect('i.sequence_id as number','i.start_date','i.target_date','s.group as state_group')
                ->selectSub(DB::table('issue_activities')->whereColumn('issue_id','i.id')->whereColumn('project_id','p.id')
                    ->whereColumn('workspace_id','p.workspace_id')->whereNull('deleted_at')->orderByDesc('created_at')->limit(1)->select('field'),'last_change');
        } else $q->selectRaw('cast(null as integer) as number,cast(null as date) as start_date,cast(null as date) as target_date,cast(null as text) as state_group,cast(null as text) as last_change');
        $q->selectRaw('cast(null as uuid) as folder');
        $q->selectRaw(($section==='watching' && $kind==='issue'?'note.note':'cast(null as text)').' as note,cast(null as text) as source,cast(null as text) as mime_type');
        return match($section){
            'recent'=>$q->whereNotNull($visit),'favorites'=>$kind==='wiki'?$q->where('pref.starred',true):$q->whereNotNull('fav.id'),
            'watching'=>$kind==='wiki'?$q->where('pref.watching',true):$q->whereNotNull('sub.id'), default=>$q,
        };
    }

    private function withFeature(Builder $query, string $feature): void
    {
        $query->whereNotExists(fn ($disabled) => $disabled->from('backtask_project_display as settings')
            ->whereColumn('settings.project_id','p.id')->where('settings.'.$feature,false));
    }

    public function note(Request $request): JsonResponse
    {
        $data=$request->validate(['note'=>'present|nullable|string|max:2000']);
        return DB::transaction(function() use($request,$data) {
            $scope=WorkspaceData::current($request,true);
            abort_unless(WorkspaceMode::enabled($scope->workspace->id),404);
            $issue=$scope->issues()->where('i.id',$request->route('issue'))->select('i.id','i.project_id')->firstOrFail();
            $subscription=DB::table('issue_subscribers')->where('workspace_id',$scope->workspace->id)->where('project_id',$issue->project_id)
                ->where('issue_id',$issue->id)->where('subscriber_id',$scope->actor)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
            $text=trim($data['note']??'');
            if ($text==='') DB::table('backtask_watch_notes')->where('subscription_id',$subscription->id)->delete();
            else DB::table('backtask_watch_notes')->upsert([['subscription_id'=>$subscription->id,'note'=>$text]],['subscription_id'],['note']);
            return response()->json(['note'=>$text]);
        });
    }

    private function resource(WorkspaceData $scope,object $row,string $term): array
    {
        $data=(array)$row;
        $root='/'.rawurlencode($scope->workspace->slug).'/projects/'.$row->project_id.'/';
        if ($row->kind === 'file') {
            $data += \App\AttachmentSearch\VisibleFiles::fileLinks($scope, $row);
        } else {
            $data['url'] = $root.match($row->kind) {
                'project'=>'home/', 'issue'=>'issues/'.$row->id.'/', 'wiki'=>'wiki/'.$row->id.'/', 'page'=>'pages/'.$row->id.'/',
            };
        }
        $data['snippet']=IssueSearch::snippet($row->body??'', $term);
        $data['watching']=(bool)$row->watching;
        unset($data['body'],$data['folder'],$data['mime_type']);
        return $data;
    }

}
