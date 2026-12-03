<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class CustomFields
{
    public const KINDS=['text','paragraph','number','date','select','multiple','checkbox','radio'];
    public const CHOICES=['select','multiple','checkbox','radio'];

    public static function catalog(string $project): array
    {
        return DB::table('backtask_custom_fields')->where('project_id',$project)->orderBy('position')->orderBy('name')->get()
            ->map(function($row){
                $row->required=(bool)$row->required;
                $row->options=json_decode($row->options,true,flags:JSON_THROW_ON_ERROR);
                $row->type_ids=json_decode($row->type_ids,true,flags:JSON_THROW_ON_ERROR);
                return $row;
            })->all();
    }

    public function handle(Request $request): JsonResponse|Response
    {
        return DB::transaction(function()use($request){
            $access=ProjectAttributes::access($request,!$request->isMethodSafe());
            if ($request->isMethodSafe()) return response()->json(['items'=>self::catalog($access->project->id),'may_manage'=>$access->project->role===20]);
            abort_unless($access->project->role===20,403);
            $id=$request->route('id');
            $old=$id?collect(self::catalog($access->project->id))->firstWhere('id',$id):null;
            abort_if($id && !$old,404);
            if ($request->isMethod('delete')) {
                abort_unless($id,405);
                self::checkChanges($old,null);
                DB::table('backtask_custom_fields')->where('id',$id)->delete();
                return response()->noContent();
            }
            abort_unless($request->isMethod('post')===(!$id),405);
            $input=$request->only(['name','kind','required','position','options','type_ids','description']);
            if ($request->has('source_field_id')) {
                abort_unless(!$id,400);
                $source=$request->validate(['source_project_id'=>'required|uuid','source_field_id'=>'required|uuid']);
                $other=ProjectAccess::resolve($request,false,projectId:$source['source_project_id']);
                abort_unless($other->project->role>=15 && $other->project->id!==$access->project->id,403);
                $field=collect(self::catalog($other->project->id))->firstWhere('id',$source['source_field_id']);
                abort_unless($field,404);
                if ($field->type_ids && !array_key_exists('type_ids',$input)) {
                    $names=ProjectAttributes::types($other)->whereIn('t.id',$field->type_ids)->get()->pluck('name')->all();
                    $targets=ProjectAttributes::types($access)->get()->whereIn('name',$names)->pluck('id')->all();
                    if (count($targets)!==count($names)) ProjectAccess::reject(['error'=>'map_issue_types'],409);
                    $input['type_ids']=$targets;
                }
                $input+=array_intersect_key((array)$field,array_flip(['name','kind','required','position','options','type_ids','description']));
            }
            $field=self::save($access,$input,$old);
            return response()->json($field,$id?200:201);
        },3);
    }

    public static function save(ProjectAccess $access,array $input,?object $old=null): object
    {
        $fields=array_replace(['required'=>false,'position'=>0,'type_ids'=>[],'options'=>[],'description'=>null],
            array_intersect_key((array)$old,array_flip(['name','kind','required','position','options','type_ids','description'])), $input);
        $data=Validator::make($fields,['name'=>'required|string|max:255','kind'=>['required','in:'.implode(',',self::KINDS)],
            'position'=>'integer|min:0|max:2147483647','required'=>'boolean','description'=>'nullable|string|max:5000',
            'options'=>'array|list|max:100','options.*'=>'required|string|max:150|distinct:strict','type_ids'=>'array|list|max:100','type_ids.*'=>'uuid|distinct'])->validate();
        $data['required']=(bool)$data['required'];
        $choices=in_array($data['kind'],self::CHOICES,true);
        abort_unless($choices===(count($data['options'])>0),422,'選択式の属性には選択肢が必要です。');
        $types=ProjectAttributes::types($access)->whereIn('t.id',$data['type_ids'])->count();
        abort_unless(count($data['type_ids'])===$types,422,'種別がこのプロジェクトにありません。');
        $id=$old?->id??(string)Str::uuid();
        if (DB::table('backtask_custom_fields')->where('project_id',$access->project->id)->where('id','<>',$id)->whereRaw('lower(name)=?',[mb_strtolower($data['name'])])->exists())
            ProjectAccess::reject(['error'=>'duplicate_name'],409);
        if ($old) self::checkChanges($old,(object)$data);
        $data['type_ids']=json_encode($data['type_ids'],JSON_THROW_ON_ERROR);
        $data['options']=json_encode($data['options'],JSON_THROW_ON_ERROR);
        DB::table('backtask_custom_fields')->updateOrInsert(['id'=>$id,'project_id'=>$access->project->id],$data);
        return collect(self::catalog($access->project->id))->firstWhere('id',$id);
    }

    public static function checkChanges(object $old,?object $next): void
    {
        if ($next && $old->kind===$next->kind && $old->options===$next->options && $old->type_ids===$next->type_ids) return;
        foreach (['issue'=>'issues','draft'=>'draft_issues'] as $owner=>$table) {
            $used=DB::table('backtask_custom_'.$owner.'_values as v')->join($table.' as i','i.id','=','v.'.$owner.'_id')->where('v.field_id',$old->id);
            if (!$next || $old->kind!==$next->kind) {
                if ($used->exists()) ProjectAccess::reject(['error'=>'attribute_in_use'],409);
                continue;
            }
            foreach ($used->select('i.type_id','v.value')->cursor() as $entry) {
                $values=(array)json_decode($entry->value,true,flags:JSON_THROW_ON_ERROR);
                if (($next->type_ids && !in_array($entry->type_id,$next->type_ids,true))
                    || (in_array($next->kind,self::CHOICES,true) && array_diff($values,$next->options)))
                    ProjectAccess::reject(['error'=>'attribute_in_use'],409);
            }
        }
    }

    public static function values(string $owner,string $id): array
    {
        return DB::table('backtask_custom_'.$owner.'_values')->where($owner.'_id',$id)->pluck('value','field_id')
            ->map(fn($v)=>json_decode($v,true,flags:JSON_THROW_ON_ERROR))->all();
    }

    public static function assign(ProjectAccess $access,string $owner,string $id,?string $type,array $input,bool $enforce): void
    {
        $definitions=self::catalog($access->project->id);
        $valid=[];
        $saved=self::values($owner,$id);
        foreach ($definitions as $field) {
            if ($field->type_ids && !in_array($type,$field->type_ids,true)) continue;
            $key=$field->id;
            $valid[$key]=true;
            $provided=array_key_exists($key,$input);
            $value=$provided?$input[$key]:($saved[$key]??null);
            $empty=$value===null||$value===''||$value===[];
            if ($field->required && $owner==='issue' && ($provided||$enforce) && $empty)
                ProjectAccess::reject(['error'=>'required_custom_field','field'=>$key,'name'=>$field->name],422);
            if (!$provided) continue;
            $record=DB::table('backtask_custom_'.$owner.'_values');
            $keys=[$owner.'_id'=>$id,'field_id'=>$key];
            if ($empty) {$record->where($keys)->delete();continue;}
            $rules=match($field->kind){
                'text'=>['string','max:255'],'paragraph'=>['string','max:65535'],'number'=>['numeric'],'date'=>['date_format:Y-m-d'],
                'select','radio'=>['string',\Illuminate\Validation\Rule::in($field->options)],
                'multiple','checkbox'=>['array','list','max:100']
            };
            $validator=Validator::make(['value'=>$value],['value'=>$rules]+(in_array($field->kind,['multiple','checkbox'],true)
                ?['value.*'=>['string','distinct:strict',\Illuminate\Validation\Rule::in($field->options)]]:[]));
            if ($validator->fails() || ($field->kind==='number'&&!is_finite((float)$value))) ProjectAccess::reject(['error'=>'invalid_custom_field','field'=>$key,'name'=>$field->name],422);
            $record->updateOrInsert($keys,['value'=>json_encode($field->kind==='number'?(float)$value:$value,JSON_THROW_ON_ERROR)]);
        }
        if (array_diff_key($input,$valid)) ProjectAccess::reject(['error'=>'inapplicable_custom_field'],422);
    }
}
