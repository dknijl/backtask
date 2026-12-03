<?php

namespace App\Backtask;

use App\Pages\PagePdfRenderer;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class WikiController
{
    public function index(Request $request): JsonResponse
    {
        $scope = WikiScope::resolve($request);
        $trashed = $request->boolean('deleted');
        if ($trashed) {
            $scope->writer();
        }
        $all = $scope->pages($trashed)->orderBy('position')->orderBy('title')->orderBy('id')->get();
        $people = DB::table('users')->whereIn('id',$all->pluck('updated_by')->unique())->pluck('display_name','id');
        $prefs = DB::table('backtask_wiki_preferences')->where('user_id',$scope->access->actor)
            ->whereIn('page_id',$all->pluck('id'))->get()->keyBy('page_id');
        $rows = $all->map(fn ($row) => $this->summary($scope,$row,$people[$row->updated_by]??'',$prefs->get($row->id)));
        $q = $request->query('q','');
        $tag = $request->query('tag','');
        abort_unless(is_string($q) && is_string($tag),400);
        $selected = $rows->filter(fn ($row,$i) => ($tag === '' || in_array($tag,$row['tags'],true))
            && ($q === '' || mb_stripos($row['title'],$q)!==false || mb_stripos($all[$i]->body,$q)!==false))->values();
        $recent = $rows->filter(fn ($row) => $prefs->get($row['id'])?->visited_at)->sortByDesc(fn ($row)=>$prefs[$row['id']]->visited_at)->take(20)->values();
        return response()->json(['pages'=>$selected,'recent'=>$recent,'tags'=>$rows->pluck('tags')->flatten()->unique()->sort()->values(),'may_write'=>$scope->mayWrite(),'may_import'=>(int)$scope->access->project->role===20]);
    }

    public function read(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $scope = WikiScope::resolve($request, true);
            $row = $scope->page($request->route('page'));
            $this->preference($scope,$row->id,['visited_at'=>now()->utc()->format('Y-m-d H:i:s.u')]);
            return response()->json($this->detail($scope,$row),headers:['Cache-Control'=>'private, no-store']);
        },3);
    }

    public function write(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $scope = WikiScope::resolve($request,true);
            $scope->writer();
            $id = $request->route('page');
            $before = $id ? $scope->page($id) : null;
            if ($before) {
                $this->matchVersion($request,$before);
            }
            if ($version = $request->route('version')) {
                $target = $this->history($scope,$before)->where('version',$version)->firstOrFail();
                $input = array_intersect_key(json_decode($target->snapshot,true,flags:JSON_THROW_ON_ERROR),self::snapshot($before));
                $force = true;
            } else {
                $input = $request->only(['title','body','tags','parent_id','position','visibility']);
                $force = false;
            }
            $data = $this->validate($scope,$input,$before);
            if ($before && !$force && $data == self::snapshot($before)) {
                return response()->json($this->detail($scope,$before));
            }
            $time = now()->utc()->format('Y-m-d H:i:s.u');
            $actor = $scope->access->actor;
            $values = $data;
            $values['tags'] = json_encode($data['tags'], JSON_THROW_ON_ERROR);
            $values += ['updated_by'=>$actor,'updated_at'=>$time,'version'=>(int)($before?->version ?? 0)+1];
            if ($before) {
                $scope->pages()->where('id',$id)->update($values);
            } else {
                $id = (string)Str::uuid();
                DB::table('backtask_wiki_pages')->insert($values+['id'=>$id,'workspace_id'=>$scope->access->project->workspace_id,
                    'project_id'=>$scope->access->project->id,'created_by'=>$actor,'created_at'=>$time]);
            }
            $row = $scope->page($id);
            self::remember($row,$actor);
            WikiMail::queue($scope,$row,$request->boolean('notify'));
            return response()->json($this->detail($scope,$row),$before ? 200 : 201);
        },3);
    }

    private function validate(WikiScope $scope, array $input, ?object $before): array
    {
        $data = array_replace($before ? self::snapshot($before) : ['title'=>'','body'=>'','tags'=>[],'visibility'=>'project','parent_id'=>null,'position'=>0],$input);
        $validator = Validator::make($data,['title'=>['required','string','max:255'],'body'=>['present','nullable','string','max:1048576'],
            'tags'=>['present','array','list','max:40'],'tags.*'=>['required','string','max:80'],'visibility'=>['required','in:project,private'],
            'parent_id'=>['nullable','uuid'],'position'=>['required','integer','min:0','max:2147483647']]);
        if ($validator->fails()) {
            ProjectAccess::reject($validator->errors()->toArray(),400);
        }
        $data['title'] = trim($data['title']);
        abort_if($data['title']==='',400);
        $data['body'] ??= '';
        $data['tags'] = array_values(array_unique(array_map('trim',$data['tags'])));
        $data['position'] = (int)$data['position'];
        if ($before && $before->visibility!==$data['visibility']) {
            abort_unless($before->created_by===$scope->access->actor,403);
            if ($scope->pages()->where('parent_id',$before->id)->exists()) {
                ProjectAccess::reject(['error'=>'move_children_first'],409);
            }
        }
        if ($parent = $data['parent_id']) {
            $seen = $before ? [$before->id=>true] : [];
            do {
                if (isset($seen[$parent])) {
                    ProjectAccess::reject(['error'=>'invalid_parent'],400);
                }
                $seen[$parent]=true;
                $candidate=$scope->pages()->where('id',$parent)->first(['parent_id','visibility']);
                if (!$candidate || $candidate->visibility!==$data['visibility']) {
                    ProjectAccess::reject(['error'=>'invalid_parent'],400);
                }
                $parent=$candidate->parent_id;
            } while ($parent);
        }
        return $data;
    }

    private function matchVersion(Request $request, object $row): void
    {
        $validator=Validator::make($request->only('base_version'),['base_version'=>['required','integer','min:1']]);
        if ($validator->fails()) {
            ProjectAccess::reject(['error'=>'base_version_required'],400);
        }
        if ((int)$row->version !== (int)$request->input('base_version')) {
            ProjectAccess::reject(['error'=>'version_conflict','current_version'=>(int)$row->version],409);
        }
    }

    public function delete(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope=WikiScope::resolve($request,true);
            $scope->writer();
            $row=$scope->page($request->route('page'));
            $this->matchVersion($request,$row);
            if ($scope->pages()->where('parent_id',$row->id)->exists()) {
                ProjectAccess::reject(['error'=>'move_children_first'],409);
            }
            $now=now()->utc()->format('Y-m-d H:i:s.u');
            $scope->pages()->where('id',$row->id)->update(['deleted_at'=>$now,'updated_at'=>$now,'updated_by'=>$scope->access->actor,'version'=>$row->version+1]);
            self::remember($scope->page($row->id,true),$scope->access->actor);
            return response()->noContent();
        },3);
    }

    public function undelete(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $scope=WikiScope::resolve($request,true);
            $scope->writer();
            $row=$scope->page($request->route('page'),true);
            abort_unless(\App\Maintenance\TrashRetention::recoveryFields($row->deleted_at)['may_restore'],410);
            $this->matchVersion($request,$row);
            $parent=$scope->pages()->where('id',$row->parent_id)->where('visibility',$row->visibility)->value('id');
            $scope->pages(true)->where('id',$row->id)->update(['parent_id'=>$parent,'deleted_at'=>null,'updated_at'=>now()->utc()->format('Y-m-d H:i:s.u'),
                'updated_by'=>$scope->access->actor,'version'=>$row->version+1]);
            $row=$scope->page($row->id);
            self::remember($row,$scope->access->actor);
            return response()->json($this->detail($scope,$row));
        },3);
    }

    private static function snapshot(object $row): array
    {
        return ['title'=>$row->title,'body'=>$row->body,'tags'=>json_decode($row->tags,true,flags:JSON_THROW_ON_ERROR),
            'visibility'=>$row->visibility,'parent_id'=>$row->parent_id,'position'=>(int)$row->position];
    }

    public static function remember(object $row,string $actor,?string $sourceAuthor=null): void
    {
        DB::table('backtask_wiki_versions')->insert(['page_id'=>$row->id,'version'=>$row->version,
            'snapshot'=>json_encode(self::snapshot($row)+['deleted_at'=>$row->deleted_at,'source_author'=>$sourceAuthor],JSON_THROW_ON_ERROR),
            'created_at'=>$row->updated_at,'created_by'=>$actor]);
    }

    private function summary(WikiScope $scope,object $row,string $name,?object $prefs): array
    {
        return ['id'=>$row->id,'title'=>$row->title,'parent_id'=>$row->parent_id,'position'=>(int)$row->position,
            'tags'=>json_decode($row->tags,true,flags:JSON_THROW_ON_ERROR),'visibility'=>$row->visibility,'version'=>(int)$row->version,
            'created_at'=>CarbonImmutable::parse($row->created_at)->utc()->toISOString(),'updated_at'=>CarbonImmutable::parse($row->updated_at)->utc()->toISOString(),
            'updated_by'=>['id'=>$row->updated_by,'display_name'=>$name],'deleted_at'=>$row->deleted_at,'may_edit'=>$scope->mayWrite(),
            'may_change_visibility'=>$scope->mayWrite() && $scope->access->actor===$row->created_by,
            'starred'=>(bool)($prefs?->starred??false),'watching'=>(bool)($prefs?->watching??false)]
            + ($row->deleted_at ? \App\Maintenance\TrashRetention::recoveryFields($row->deleted_at) : []);
    }

    private function detail(WikiScope $scope,object $row): array
    {
        $actor=DB::table('users')->where('id',$row->updated_by)->value('display_name')??'';
        $prefs=DB::table('backtask_wiki_preferences')->where('page_id',$row->id)->where('user_id',$scope->access->actor)->first();
        return $this->summary($scope,$row,$actor,$prefs)+['may_copy_document'=>$scope->mayWrite() && (bool)DB::table('projects')->where('id',$scope->access->project->id)->value('page_view'),'body'=>$row->body,'attachments'=>WikiAttachments::listFor($scope,$row->id)]+(new WikiMarkdown($scope,$row->id))->render($row->body);
    }

    private function history(WikiScope $scope, object $page): \Illuminate\Database\Query\Builder
    {
        return DB::table('backtask_wiki_versions as v')->join('users as u','u.id','=','v.created_by')
            ->where('page_id',$page->id)->when($page->created_by!==$scope->access->actor,
                fn($query)=>$query->where('v.snapshot->visibility','project'))
            ->select('v.*','u.display_name')->orderByDesc('v.version');
    }

    public function versions(Request $request): JsonResponse
    {
        $scope=WikiScope::resolve($request);
        $row=$scope->page($request->route('page'));
        $rows=$this->history($scope,$row);
        $render=static fn($v)=>json_decode($v->snapshot,true,flags:JSON_THROW_ON_ERROR)+['version'=>(int)$v->version,
            'created_at'=>CarbonImmutable::parse($v->created_at)->utc()->toISOString(),'created_by'=>['id'=>$v->created_by,'display_name'=>$v->display_name]];
        if ($v=$request->route('version')) {
            return response()->json($render($rows->where('version',$v)->firstOrFail()));
        }
        return response()->json($rows->get()->map($render));
    }

    public function diff(Request $request): JsonResponse
    {
        $scope=WikiScope::resolve($request);
        $page=$scope->page($request->route('page'));
        $from=(int)$request->query('from');$to=(int)$request->query('to');
        $old=json_decode($this->history($scope,$page)->where('version',$from)->firstOrFail()->snapshot,true,flags:JSON_THROW_ON_ERROR);
        $new=json_decode($this->history($scope,$page)->where('version',$to)->firstOrFail()->snapshot,true,flags:JSON_THROW_ON_ERROR);
        return response()->json(['from'=>$from,'to'=>$to,'lines'=>WikiDiff::lines($old['body'],$new['body'])]);
    }

    public function preview(Request $request): JsonResponse
    {
        $scope=WikiScope::resolve($request);
        $scope->writer();
        $id=$request->input('page_id');
        if ($id!==null) {abort_unless(is_string($id)&&Str::isUuid($id),400);$scope->page($id);}
        $body=$request->input('body')??'';
        abort_unless(is_string($body)&&strlen($body)<=4194304,400);
        return response()->json((new WikiMarkdown($scope,$id))->render($body));
    }

    public function links(Request $request): JsonResponse
    {
        $scope=WikiScope::resolve($request);
        $term=$request->query('q','');
        abort_unless(is_string($term),400);
        $match='%'.addcslashes(mb_strtolower($term),'%_\\').'%';
        $pages=$scope->pages()->whereRaw('lower(title) LIKE ? ESCAPE ?',[$match,'\\'])->orderBy('title')->limit(50)->get(['id','title'])
            ->map(fn($p)=>['id'=>$p->id,'title'=>$p->title,'url'=>$scope->base().$p->id.'/']);
        $issues=WorkItemRead::query($scope->access)->whereRaw('lower(i.name) LIKE ? ESCAPE ?',[$match,'\\'])->orderByDesc('i.created_at')->limit(50)->get(['i.id','i.name']);
        return response()->json(['pages'=>$pages,'issues'=>$issues->map(fn($i)=>['id'=>$i->id,'title'=>$i->name,
            'url'=>'/'.rawurlencode($scope->slug).'/projects/'.$scope->access->project->id.'/issues/'.$i->id.'/'])]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return DB::transaction(function() use($request) {
            $scope=WikiScope::resolve($request,true);
            $row=$scope->page($request->route('page'));
            $validator=Validator::make($request->only(['watching','starred']),['watching'=>'sometimes|boolean','starred'=>'sometimes|boolean']);
            if ($validator->fails() || !$validator->validated()) {ProjectAccess::reject(['error'=>'invalid_preferences'],400);}
            $values=array_map(fn($value)=>(bool)$value,$validator->validated());
            $this->preference($scope,$row->id,$values);
            return response()->json($this->detail($scope,$row));
        },3);
    }

    private function preference(WikiScope $scope,string $id,array $values): void
    {
        DB::table('backtask_wiki_preferences')->updateOrInsert(['page_id'=>$id,'user_id'=>$scope->access->actor],$values);
    }

    public function pdf(Request $request,PagePdfRenderer $renderer): Response
    {
        $scope=WikiScope::resolve($request);
        $page=$scope->page($request->route('page'));
        $result=(new WikiMarkdown($scope,$page->id))->render($page->body, true);
        $toc='';
        foreach($result['headings'] as $heading){$toc.='<li><a href="#'.e($heading['id']).'">'.e($heading['text']).'</a></li>';}
        $pdf=$renderer->renderHtml($page->title,($toc?'<ul>'.$toc.'</ul>':'').$result['html']);
        WikiScope::resolve($request)->page($page->id);
        return response($pdf,200,['Content-Type'=>'application/pdf','Content-Disposition'=>"attachment; filename=wiki.pdf; filename*=UTF-8''".rawurlencode($page->title.'.pdf'),
            'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }
}
