<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectTaxonomy;
use App\Workspaces\Projects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class ProjectConfiguration
{
    private const FORMAT='backtask-project-1';
    private const FLAGS=['cycle_view','module_view','issue_views_view','page_view','intake_view','issue_list_panel_enabled'];
    private const FIELDS=[
        'types'=>['name','position','color','title_template','body_template','is_default'],
        'categories'=>['name','position'],
        'versions'=>['name','position','description','start_date','due_date','archived'],
        'custom_fields'=>['name','position','kind','description','required','options','type_names'],
        'states'=>['name','group','color','sequence','description','default'],
        'labels'=>['name','color','sort_order','description','parent_name'],
    ];

    public static function snapshot(ProjectAccess $access): array
    {
        $p=DB::table('projects')->where('id',$access->project->id)->firstOrFail(['timezone',...self::FLAGS]);
        $settings=['timezone'=>$p->timezone];
        foreach (self::FLAGS as $key) $settings[$key]=(bool)$p->$key;
        $result=['format'=>self::FORMAT,'project'=>$settings,'display'=>ProjectDisplay::get($access->project->id)];
        $types=collect(ProjectAttributes::rows($access,'types'));
        $typeNames=$types->pluck('name','id');
        foreach (self::FIELDS as $kind=>$fields) {
            $rows=match ($kind) {
                'types'=>$types,'categories','versions'=>collect(ProjectAttributes::rows($access,$kind)),
                'custom_fields'=>collect(CustomFields::catalog($access->project->id)),
                default=>(new ProjectTaxonomy($access,$kind==='states'))->rows()->get(),
            };
            $names=$rows->pluck('name','id');
            $result[$kind]=$rows->sortBy('name',SORT_STRING)->values()->map(function($row) use($kind,$fields,$names,$typeNames){
                $data=(array)$row;
                if ($kind==='labels') $data['parent_name']=$names[$row->parent_id]??null;
                if ($kind==='states') $data['default']=(bool)$row->default;
                if ($kind==='custom_fields') $data['type_names']=array_values(array_map(fn($id)=>$typeNames[$id],$row->type_ids));
                $out=[];
                foreach ($fields as $field) $out[$field]=$data[$field]??null;
                return $out;
            })->all();
        }
        return $result;
    }

    public static function initialize(Request $request,string $id): void
    {
        $mode=$request->input('backtask_template');
        if ($mode===null || $mode==='empty') return;
        abort_unless(!$request->routeIs('external.*') && in_array($mode,['sample','settings'],true),422);
        $destination=ProjectAccess::resolve($request,true,projectId:$id);
        abort_unless(WorkspaceMode::enabled($destination->project->workspace_id),404);
        if ($mode==='settings') {
            $source=$request->input('settings');
            if ($sourceId=$request->input('source_project_id')) {
                abort_unless(is_string($sourceId) && Str::isUuid($sourceId) && $source===null,422);
                $other=ProjectAccess::resolve($request,false,projectId:$sourceId);
                abort_unless($other->project->role===20 && $other->project->id!==$id,403);
                $source=self::snapshot($other);
            }
            abort_unless(is_array($source) && strlen(json_encode($source,JSON_THROW_ON_ERROR))<=2097152,422);
            self::import($destination,$source);
            return;
        }
        self::import($destination,['format'=>self::FORMAT,'types'=>[['name'=>'タスク','color'=>'#317568','position'=>0,'is_default'=>true],
            ['name'=>'不具合','color'=>'#BA5652','position'=>1]],'categories'=>[['name'=>'準備'],['name'=>'リリース']],
            'versions'=>[['name'=>'初回リリース','description'=>'最初に公開する範囲']]]); 
        $route=clone $request->route();
        $route->setParameter('project',$id);
        foreach (['チームの進め方を決める','最初の課題を確認する'] as $name) {
            $create=clone $request;
            $create->setRouteResolver(fn()=>$route);
            $create->replace(['name'=>$name]);
            app(\App\WorkItems\WorkItemWrite::class)->save($create);
        }
    }

    private static function digest(array $data): string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    }

    public static function import(ProjectAccess $access,array $source,bool $replace=false): void
    {
        abort_unless(($source['format']??'')===self::FORMAT,422,'設定ファイルの形式を確認してください。');
        abort_if(array_diff(array_keys($source),['format','project','display',...array_keys(self::FIELDS)]),422,'設定以外のデータを含んでいます。');
        $project=$access->project->id;
        if (isset($source['project'])) {
            $rules=['timezone'=>'sometimes|timezone:all']+array_fill_keys(self::FLAGS,'sometimes|boolean');
            abort_if(!is_array($source['project'])||array_diff_key($source['project'],$rules),422);
            $values=Validator::make($source['project'],$rules)->validate();
            if ($values) DB::table('projects')->where('id',$project)->update($values+['updated_at'=>now(),'updated_by_id'=>$access->actor]);
            if ($values['intake_view']??false) Projects::ensureIntake($access->project->workspace_id,$project,$access->project->name,$access->actor);
        }
        if (isset($source['display'])) {
            abort_unless(is_array($source['display']),422);
            ProjectDisplay::save($project,$source['display']);
        }
        $obsolete=[];
        foreach (self::FIELDS as $kind=>$fields) {
            if (!isset($source[$kind])) continue;
            $rows=$source[$kind];
            abort_unless(is_array($rows) && array_is_list($rows) && count($rows)<=300,422);
            $names=[];
            foreach ($rows as $entry) {
                abort_unless(is_array($entry) && !array_diff(array_keys($entry),$fields) && is_string($entry['name']??null) && trim($entry['name'])!=='',422);
                $name=mb_strtolower($entry['name']);
                abort_if(isset($names[$name]),409,'設定ファイル内に重複した名前があります。');
                $names[$name]=true;
            }
            $taxonomy=in_array($kind,['states','labels'],true)?new ProjectTaxonomy($access,$kind==='states'):null;
            $existing=match ($kind) {
                'states','labels'=>$taxonomy->rows()->get(),'types'=>ProjectAttributes::types($access)->get(),
                'custom_fields'=>collect(CustomFields::catalog($project)),default=>collect(ProjectAttributes::rows($access,$kind)),
            };
            $keyed=$existing->keyBy(fn($row)=>mb_strtolower($row->name));
            $pendingParents=[];
            $default=null;
            foreach ($rows as $entry) {
                $key=mb_strtolower($entry['name']);
                $old=$keyed->get($key);
                if ($kind==='custom_fields') {
                    $typeNames=$entry['type_names']??[];
                    abort_unless(is_array($typeNames)&&array_is_list($typeNames)&&!array_filter($typeNames,fn($v)=>!is_string($v)),422);
                    $types=ProjectAttributes::types($access)->get()->keyBy('name');
                    $entry['type_ids']=array_map(fn($name)=>($types->get($name)??abort(422,'種別が見つかりません。'))->id,$typeNames);
                    unset($entry['type_names']);
                    CustomFields::save($access,$entry,$old);
                } elseif ($taxonomy) {
                    $row=$taxonomy->save($entry,$old);
                    if ($kind==='states' && ($entry['default']??false)) {abort_if($default!==null,422);$default=$row->id;}
                    if ($kind==='labels') $pendingParents[$row->id]=$entry['parent_name']??null;
                    $keyed->put($key,$row);
                    // The Plane create action appends the new row; restore the exported order.
                    $order=$kind==='states'?'sequence':'sort_order';
                    if (isset($entry[$order]) && (float)$row->$order!==(float)$entry[$order]) $taxonomy->save([$order=>$entry[$order]],$row);
                } else {
                    $id=ProjectAttributes::store($access,$kind,$entry,$old);
                    if ($kind==='types' && ($entry['is_default']??false)) {abort_if($default!==null,422);$default=$id;}
                }
            }
            if ($default!==null && $kind==='states') $taxonomy->markDefault($default);
            if ($default!==null && $kind==='types') {
                $assoc=DB::table('project_issue_types')->where('project_id',$project)->whereNull('deleted_at');
                (clone $assoc)->update(['is_default'=>false]);$assoc->where('issue_type_id',$default)->update(['is_default'=>true]);
            }
            foreach ($pendingParents as $id=>$parentName) {
                abort_unless($parentName===null || is_string($parentName),422);
                $parent=$parentName===null?null:($keyed->get(mb_strtolower($parentName))??abort(422,'親ラベルが見つかりません。'))->id;
                $row=$taxonomy->rows()->where('id',$id)->firstOrFail();
                if ($row->parent_id!==$parent) $taxonomy->save(['parent'=>$parent],$row);
            }
            if ($replace) $obsolete[$kind]=$existing->filter(fn($r)=>!isset($names[mb_strtolower($r->name)]));
        }
        foreach (['custom_fields','categories','versions','types','labels','states'] as $kind) {
            foreach ($obsolete[$kind]??[] as $row) {
                if ($kind==='custom_fields') {
                    CustomFields::checkChanges($row,null);
                    DB::table('backtask_custom_fields')->where('id',$row->id)->delete();
                } elseif ($kind==='states'||$kind==='labels') {
                    if ($kind==='labels') {
                        foreach (['issue_labels','draft_issue_labels','page_labels'] as $table)
                            if (DB::table($table)->where('label_id',$row->id)->whereNull('deleted_at')->exists()) ProjectAccess::reject(['error'=>'attribute_in_use'],409);
                    }
                    (new ProjectTaxonomy($access,$kind==='states'))->remove($row);
                } else ProjectAttributes::remove($access,$kind,$row);
            }
        }
    }

    public function handle(Request $request): JsonResponse
    {
        return DB::transaction(function() use($request) {
            $access=ProjectAttributes::access($request,!$request->isMethodSafe());
            abort_unless($access->project->role===20,403);
            $project=$access->project->id;
            $before=self::snapshot($access);
            $backups=DB::table('backtask_project_config_backups')->where('project_id',$project);
            if ($request->isMethodSafe()) {
                return response()->json(['settings'=>$before,'backups'=>$backups->orderByDesc('created_at')->limit(30)->get(['id','created_at','restored_at'])]);
            }
            $action=$request->route('action');
            if ($action==='restore') {
                $backup=$backups->where('id',$request->route('backup'))->firstOrFail();
                abort_if($backup->restored_at || !hash_equals($backup->after_hash,self::digest($before)),409,'設定が変更されています。');
                self::import($access,json_decode($backup->previous,true,flags:JSON_THROW_ON_ERROR),true);
                $backups->where('id',$backup->id)->update(['restored_at'=>now()]);
                return response()->json(['settings'=>self::snapshot($access)]);
            }
            $source=$request->input('settings');
            abort_unless(is_array($source) && strlen(json_encode($source,JSON_THROW_ON_ERROR))<=2097152,422);
            $token=hash_hmac('sha256',json_encode([$project,$access->actor,$before,$source],JSON_THROW_ON_ERROR),config('app.key'));
            if ($action==='apply') abort_unless(is_string($request->input('confirmation')) && hash_equals($token,$request->input('confirmation')),409,'最新の差分を確認してください。');
            if ($action==='preview') DB::beginTransaction();
            try {self::import($access,$source);$after=self::snapshot($access);}
            finally {if ($action==='preview') DB::rollBack();}
            $diff=[];
            foreach ($after as $kind=>$values) {
                if ($before[$kind]===$values || $kind==='format') continue;
                if (in_array($kind,['project','display'],true)) {
                    foreach ($values as $key=>$v) if (($before[$kind][$key]??null)!==$v) $diff[]=['section'=>$kind,'name'=>$key,'from'=>$before[$kind][$key]??null,'to'=>$v];
                } else {
                    $old=collect($before[$kind])->keyBy('name');
                    foreach ($values as $row) if ($old->get($row['name'])!==$row) $diff[]=['section'=>$kind,'name'=>$row['name'],'from'=>$old->get($row['name']),'to'=>$row];
                }
            }
            $backup=null;
            if ($action==='apply' && $diff) {
                $backup=(string)Str::uuid();
                $backups->insert(['id'=>$backup,'project_id'=>$project,'created_by'=>$access->actor,'previous'=>json_encode($before,JSON_THROW_ON_ERROR),
                    'after_hash'=>self::digest($after),'created_at'=>now()]);
            }
            return response()->json(['changes'=>$diff,'confirmation'=>$token,'backup_id'=>$backup]);
        },3);
    }
}
