<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProjectAttributes
{
    public static function access(Request $request, bool $lock=false): ProjectAccess
    {
        $access=ProjectAccess::resolve($request,$lock);
        abort_unless(WorkspaceMode::enabled($access->project->workspace_id),404);
        return $access;
    }

    public static function types(ProjectAccess $access): Builder
    {
        return DB::table('project_issue_types as pt')->join('issue_types as t','t.id','=','pt.issue_type_id')
            ->leftJoin('backtask_type_settings as b','b.project_type_id','=','pt.id')
            ->where('pt.project_id',$access->project->id)->where('pt.workspace_id',$access->project->workspace_id)
            ->whereColumn('t.workspace_id','pt.workspace_id')->whereNull('pt.deleted_at')->whereNull('t.deleted_at')->where('t.is_active',true)
            ->select('t.id','pt.id as association','pt.is_default','b.title_template','b.body_template')
            ->selectRaw("coalesce(b.name,t.name) as name, coalesce(b.color,'#4677b8') as color, coalesce(b.position,pt.level) as position");
    }

    public static function rows(ProjectAccess $access,string $kind): array
    {
        if ($kind==='types') {
            return self::types($access)->orderBy('position')->orderBy('name')->get()->map(function($type){
                unset($type->association);
                $type->is_default=(bool)$type->is_default;
                return $type;
            })->all();
        }
        $rows=DB::table('backtask_'.$kind)->where('project_id',$access->project->id)->orderBy('position')->orderBy('name')->get();
        if ($kind==='versions' && $rows->isNotEmpty()) {
            $counts=WorkItemRead::query($access)->join('backtask_issue_versions as a','a.issue_id','=','i.id')->where('a.usage','milestone')
                ->whereIn('a.version_id',$rows->pluck('id'))->select('a.version_id')->selectRaw('count(*) as total, sum(case when s."group" = ? then 1 else 0 end) as completed',['completed'])
                ->groupBy('a.version_id')->get()->keyBy('version_id');
            foreach ($rows as $row) {
                $progress=$counts->get($row->id);
                $row->archived=(bool)$row->archived;
                $row->progress=['total'=>(int)($progress?->total??0),'completed'=>(int)($progress?->completed??0)];
            }
        }
        return $rows->all();
    }

    public function index(Request $request): JsonResponse
    {
        $access=self::access($request);
        if ($kind=$request->route('kind')) {
            return response()->json(['items'=>self::rows($access,$kind),'may_manage'=>$access->project->role===20]);
        }
        $result=['may_manage'=>$access->project->role===20,'custom_fields'=>CustomFields::catalog($access->project->id)];
        foreach (['types','categories','versions'] as $kind) {$result[$kind]=self::rows($access,$kind);}
        return response()->json($result);
    }

    public function change(Request $request): JsonResponse|Response
    {
        return DB::transaction(function() use($request){
            $access=self::access($request,true);
            abort_unless($access->project->role===20,403);
            $kind=$request->route('kind');
            $id=$request->route('id');
            abort_unless($request->isMethod('POST')===($id===null),405);
            $existing=null;
            if ($id) {
                $existing=$kind==='types'?self::types($access)->where('t.id',$id)->firstOrFail()
                    :DB::table('backtask_'.$kind)->where('project_id',$access->project->id)->where('id',$id)->firstOrFail();
            }
            if ($request->isMethod('DELETE')) {
                self::remove($access,$kind,$existing);
                return response()->noContent();
            }
            $id=self::store($access,$kind,$request->all(),$existing);
            return response()->json(collect(self::rows($access,$kind))->firstWhere('id',$id),$existing?200:201);
        },3);
    }

    public static function store(ProjectAccess $access,string $kind,array $input,?object $existing=null): string
    {
        $id=$existing?->id;
        $rules=['name'=>[$id?'sometimes':'required','required','string','max:255'],'position'=>'sometimes|integer|min:0|max:2147483647'];
        if ($kind==='types') {
            $rules+=['color'=>['sometimes','regex:/^#[0-9a-fA-F]{6}$/D'],'title_template'=>'sometimes|nullable|string|max:255','body_template'=>'sometimes|nullable|string|max:100000'];
        } elseif ($kind==='versions') {
            $rules+=['start_date'=>'sometimes|nullable|date_format:Y-m-d','due_date'=>'sometimes|nullable|date_format:Y-m-d',
                'description'=>'sometimes|nullable|string|max:100000','archived'=>'sometimes|boolean'];
        }
        $data=\Illuminate\Support\Facades\Validator::make($input,$rules)->validate();
        if (isset($data['name'])) {
            $name=mb_strtolower($data['name']);
            $dupe=$kind==='types'?DB::query()->fromSub(self::types($access),'visible')
                :DB::table('backtask_'.$kind)->where('project_id',$access->project->id);
            abort_if($dupe->when($id,fn($q)=>$q->where('id','<>',$id))->whereRaw('lower(name)=?',[$name])->exists(),409,'同じ名前が使われています。');
        }
        if ($kind==='types') {
            $id=self::saveType($access,$existing,$data);
        } else {
            $start=array_key_exists('start_date',$data)?$data['start_date']:($existing->start_date??null);
            $due=array_key_exists('due_date',$data)?$data['due_date']:($existing->due_date??null);
            abort_if($start && $due && $start>$due,422,'期限は開始日以降を指定してください。');
            if ($existing) {
                if ($data) DB::table('backtask_'.$kind)->where('id',$id)->where('project_id',$access->project->id)->update($data);
            } else {
                $id=(string)Str::uuid();
                DB::table('backtask_'.$kind)->insert($data+['project_id'=>$access->project->id,'id'=>$id]);
            }
        }
        return $id;
    }

    private static function saveType(ProjectAccess $access,?object $existing,array $data): string
    {
        $id=$existing?->id??(string)Str::uuid();
        $association=$existing?->association??(string)Str::uuid();
        if (!$existing) {
            $stamp=['created_by_id'=>$access->actor,'updated_by_id'=>$access->actor,'workspace_id'=>$access->project->workspace_id,'created_at'=>now(),'updated_at'=>now()];
            $first=!self::types($access)->exists();
            DB::table('issue_types')->insert($stamp+['id'=>$id,'name'=>$data['name'],'description'=>'','logo_props'=>'{}',
                'is_active'=>true,'is_default'=>false,'is_epic'=>false,'level'=>0]);
            DB::table('project_issue_types')->insert($stamp+['id'=>$association,'issue_type_id'=>$id,'project_id'=>$access->project->id,
                'is_default'=>$first,'level'=>$data['position']??0]);
        }
        if ($data) DB::table('backtask_type_settings')->updateOrInsert(['project_type_id'=>$association],$data);
        return $id;
    }

    public static function remove(ProjectAccess $access,string $kind,object $row): void
    {
        if ($kind==='types') {
            foreach (CustomFields::catalog($access->project->id) as $field) {
                if (in_array($row->id,$field->type_ids,true)) ProjectAccess::reject(['error'=>'attribute_in_use'],409);
            }
            foreach (['issues','draft_issues'] as $table) {
                $used=DB::table($table)->where('project_id',$access->project->id)->where('type_id',$row->id)->whereNull('deleted_at')->exists();
                if ($used) ProjectAccess::reject(['error'=>'attribute_in_use'],409);
            }
            DB::table('project_issue_types')->where('id',$row->association)->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$access->actor]);
            if ($row->is_default) {
                $next=self::types($access)->orderBy('position')->orderBy('name')->first();
                if ($next) DB::table('project_issue_types')->where('id',$next->association)->update(['is_default'=>true,'updated_at'=>now(),'updated_by_id'=>$access->actor]);
            }
            return;
        }
        $tables=['backtask_issue_'.$kind,'backtask_draft_'.$kind];
        $key=$kind==='versions'?'version_id':'category_id';
        foreach ($tables as $table) {
            if (DB::table($table)->where($key,$row->id)->exists()) ProjectAccess::reject(['error'=>'attribute_in_use'],409);
        }
        DB::table('backtask_'.$kind)->where('project_id',$access->project->id)->where('id',$row->id)->delete();
    }
}
