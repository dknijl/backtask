<?php

namespace App\AttachmentSearch;

use App\Assets\AttachmentPreview;
use App\Backtask\IssueSearch;
use App\Backtask\WorkspaceMode;
use App\Personal\WorkspaceData;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class VisibleFiles
{
    /** Scope the live source and its parent before counting, matching or paginating any indexed content. */
    public static function entries(WorkspaceData $scope, ?string $project=null, string $term=''): Builder
    {
        $issues=$scope->issues()->joinSub(IndexAttachment::candidates('issue')->select('a.*'),'f',fn($j)=>
            $j->on('f.issue_id','=','i.id')->on('f.project_id','=','p.id')->on('f.workspace_id','=','p.workspace_id'));
        $name=DB::getDriverName()==='sqlite'?"json_extract(f.attributes, '$.name')":"f.attributes->>'name'";
        $normalized = IssueSearch::normalize($term);
        $pattern = $term === '' ? null : '%'.strtr($normalized, ['!'=>'!!','%'=>'!%','_'=>'!_']).'%';
        $expression = TrigramIndex::expression($normalized);
        if ($expression !== null) $issues->whereIn('f.id',TrigramIndex::candidates('issue'));
        $queries=[self::select($issues,'issue',$name,'i.id','f.updated_at',$pattern)];
        $queries[]=self::documents($scope,$project,$name,$pattern,$expression);
        if (WorkspaceMode::enabled($scope->workspace->id)) {
            $wiki=$scope->projects()->join('backtask_wiki_pages as w',fn($j)=>$j->on('w.project_id','=','p.id')->on('w.workspace_id','=','p.workspace_id'))
                ->whereNull('w.deleted_at')->where(fn($q)=>$q->where('w.visibility','project')->orWhere('w.created_by',$scope->actor))
                ->join('backtask_wiki_attachments as f','f.page_id','=','w.id')->whereNull('f.deleted_at');
            if ($expression !== null) $wiki->whereIn('f.id',TrigramIndex::candidates('wiki'));
            $queries[]=self::select($wiki,'wiki','f.name','w.id','f.created_at',$pattern);
            $shared=$scope->projects()->join('backtask_shared_files as f','f.project_id','=','p.id')->where('f.kind','file')
                ->whereNotExists(fn($q)=>$q->from('backtask_project_display as d')->whereColumn('d.project_id','p.id')->where('d.shared_files',false));
            if ($expression !== null) $shared->whereIn('f.id',TrigramIndex::candidates('shared'));
            $queries[]=self::select($shared,'shared','f.name','f.parent_id','f.updated_at',$pattern);
        }
        $union=array_shift($queries);
        foreach ($queries as $q) $union->unionAll($q);
        return TrigramIndex::scopedRows($union,$expression)->when($project,fn($q)=>$q->where('project_id',$project));
    }

    private static function documents(WorkspaceData $scope,?string $project,string $title,?string $pattern,?string $expression): Builder
    {
        $links=$scope->pages()->when($project,fn($q)=>$q->where('p.id',$project))
            ->joinSub(IndexAttachment::candidates('document')->select('a.*'),'a',fn($j)=>$j->on('a.page_id','=','e.id')->on('a.workspace_id','=','e.workspace_id'))
            ->where(fn($q)=>$q->whereNull('a.project_id')->orWhereColumn('a.project_id','p.id'))
            ->selectRaw('a.id as attachment_id,p.id as project_id,row_number() over(partition by a.id order by p.id) as position');
        if ($expression !== null) $links->whereIn('a.id',TrigramIndex::candidates('document'));
        // A workspace upload can belong to a document linked to several projects. Pick one authorized route.
        $rows=DB::query()->fromSub($links,'eligible')->where('eligible.position',1)->join('file_assets as f','f.id','=','eligible.attachment_id')
            ->join('projects as p','p.id','=','eligible.project_id');
        return self::select($rows,'document',$title,'f.page_id','f.updated_at',$pattern);
    }

    private static function select(Builder $query,string $source,string $title,string $parent,string $updated,?string $pattern): Builder
    {
        $query->leftJoin(IndexAttachment::table($source).' as idx','idx.attachment_id','=','f.id');
        if ($pattern !== null) {
            $name = IssueSearch::normalizedColumn("coalesce($title,'')");
            $body = IssueSearch::normalizedColumn("coalesce(idx.body,'')");
            if (DB::getDriverName() === 'sqlite') {
                $body = FoldedBody::expression();
            }
            $query->where(fn($q) => $q->whereRaw("$name LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("$body LIKE ? ESCAPE '!'", [$pattern]));
        }
        $mime = in_array($source, ['issue', 'document'], true)
            ? (DB::getDriverName() === 'sqlite' ? "json_extract(f.attributes, '$.type')" : "f.attributes->>'type'")
            : 'f.mime_type';
        return $query->selectRaw("f.id as id,cast('file' as text) as kind,coalesce($title,'') as title,coalesce(idx.body,'') as body,$updated as activity_at,
                p.id as project_id,p.name as project_name,p.identifier,cast(null as uuid) as favorite_id,0 as watching,
                cast(null as integer) as number,cast(null as date) as start_date,cast(null as date) as target_date,
                cast(null as text) as state_group,cast(null as text) as last_change,$parent as folder,cast(null as text) as note,
                cast(? as text) as source,$mime as mime_type",[$source]);
    }

    public static function url(WorkspaceData $scope,object $row): string
    {
        $base='/'.rawurlencode($scope->workspace->slug).'/projects/'.$row->project_id.'/';
        return $base.match($row->source) {
            'issue'=>'issues/'.$row->folder.'/',
            'wiki'=>'wiki/'.$row->folder.'/',
            'document'=>'pages/'.$row->folder.'/',
            'shared'=>'files/?'.http_build_query(['folder'=>$row->folder,'file'=>$row->id]),
        };
    }

    public static function fileLinks(WorkspaceData $scope, object $row): array
    {
        $slug = rawurlencode($scope->workspace->slug);
        $project = '/api/workspaces/'.$slug.'/projects/'.$row->project_id.'/';
        $assets = '/api/assets/v2/workspaces/'.$slug.'/';
        $source = match ($row->source) {
            'shared' => $project.'shared-files/'.$row->id.'/content/',
            'wiki' => $project.'wiki/'.$row->folder.'/attachments/'.$row->id.'/',
            'issue' => $assets.'projects/'.$row->project_id.'/issues/'.$row->folder.'/attachments/'.$row->id.'/',
            'document' => $assets.$row->id.'/',
        };
        $download = match ($row->source) {
            'shared', 'wiki' => $source.'?download=1',
            default => $source,
        };
        return [
            'url'=>self::url($scope, $row),
            'download_url'=>$download,
            'preview_url'=>AttachmentPreview::supports($row->title, $row->mime_type) ? $source.'?preview=1' : null,
        ];
    }

    public static function quickSearch(WorkspaceData $scope,string $term,?string $project): array
    {
        $query=self::entries($scope,$project,$term);
        return $query->orderByDesc('activity_at')->orderBy('id')->limit(25)->get()->map(fn($row)=>[
            'id'=>$row->id,'kind'=>'file','source'=>$row->source,'project_id'=>$row->project_id,'project_name'=>$row->project_name,
            'identifier'=>$row->identifier,'name'=>$row->title,
            'snippet'=>IssueSearch::snippet($row->body??'',$term),
        ] + self::fileLinks($scope, $row))->all();
    }
}
