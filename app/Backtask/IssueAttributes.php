<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueAttributes
{
    private const LINKS = [
        'category_ids'=>['categories','category_id',null],
        'version_ids'=>['versions','version_id','version'],
        'milestone_ids'=>['versions','version_id','milestone'],
    ];

    public static function defaults(ProjectAccess $access, Request $request, bool $creating): void
    {
        if (!$request->hasAny(['type_id',...array_keys(self::LINKS)])) return;
        abort_unless(!$access->external && WorkspaceMode::enabled($access->project->workspace_id),404);
        if (!$request->has('type_id')) return;
        $id=$request->input('type_id');
        $type=is_string($id)&&Str::isUuid($id)?ProjectAttributes::types($access)->where('t.id',$id)->first():null;
        if (!$type) ProjectAccess::reject(['type_id'=>['このプロジェクトの種別を指定してください。']],400);
        if ($creating) {
            if (!$request->filled('name') && $type->title_template) $request->merge(['name'=>$type->title_template]);
            if (!$request->has('description_html') && $type->body_template) {
                $request->merge(['description_html'=>'<p>'.nl2br(e($type->body_template),false).'</p>']);
            }
        }
    }

    public static function extract(array &$data): array
    {
        $links=array_intersect_key($data,self::LINKS);
        $data=array_diff_key($data,self::LINKS);
        return $links;
    }

    private static function links(array $info,bool $draft=false): Builder
    {
        [$kind,$key,$usage]=$info;
        return DB::table('backtask_'.($draft?'draft':'issue').'_'.$kind.' as j')->join('backtask_'.$kind.' as a','a.id','=','j.'.$key)
            ->when($usage,fn($q)=>$q->where('j.usage',$usage));
    }

    public static function project(Builder $query, ProjectAccess $access): void
    {
        $custom=DB::table('backtask_custom_issue_values as cv')->join('backtask_custom_fields as cf','cf.id','=','cv.field_id')
            ->whereColumn('cf.project_id','i.project_id')->whereColumn('cv.issue_id','i.id');
        $values=DB::connection()->getDriverName()==='sqlite'?'json_group_object(cv.field_id,json(cv.value))':'json_object_agg(cv.field_id,cv.value)';
        $query->selectSub($custom->selectRaw($values),'custom_fields');
        foreach (self::LINKS as $field=>$info) {
            $rows=self::links($info)->whereColumn('a.project_id','i.project_id')->whereColumn('j.issue_id','i.id');
            $aggregate=DB::connection()->getDriverName()==='sqlite'?'json_group_array(a.id)':'json_agg(a.id ORDER BY a.id)';
            $query->selectSub($rows->selectRaw($aggregate),$field);
        }
    }

    public static function assign(ProjectAccess $access,string $issue,array $input,bool $draft=false): array
    {
        $owner=$draft?'draft':'issue';
        $changes=[];
        foreach ($input as $field=>$ids) {
            [$kind,$key,$usage]=self::LINKS[$field];
            $existing=self::links(self::LINKS[$field],$draft)->where('j.'.$owner.'_id',$issue)->where('a.project_id',$access->project->id)->pluck('a.id')->all();
            $new=array_values(array_diff($ids,$existing));
            $eligible=DB::table('backtask_'.$kind)->where('project_id',$access->project->id)->whereIn('id',$new)
                ->when($usage,fn($q)=>$q->where('archived',false))->count();
            if ($eligible!==count($new)) ProjectAccess::reject([$field=>['このプロジェクトの利用可能な属性を選んでください。']],400);
            $removed=array_values(array_diff($existing,$ids));
            if (!$new && !$removed) continue;
            $keys=[$owner.'_id'=>$issue]+($usage?['usage'=>$usage]:[]);
            $table=DB::table('backtask_'.$owner.'_'.$kind);
            if ($removed) (clone $table)->where($keys)->whereIn($key,$removed)->delete();
            if ($new) $table->insert(array_map(fn($id)=>$keys+[$key=>$id],$new));
            $changes[$field]=[$existing,$ids];
        }
        return $changes;
    }

    public static function draft(object $row): array
    {
        $data=[];
        foreach (self::LINKS as $key=>$info) {
            $data[$key]=self::links($info,true)->where('a.project_id',$row->project_id)->where('j.draft_id',$row->id)->pluck('a.id')->all();
        }
        return $data;
    }

    public static function filter(ProjectAccess $access,Request $request,Builder $query): void
    {
        $filters=['type_ids'=>null]+self::LINKS;
        if (!$request->hasAny(array_keys($filters))) return;
        abort_unless(WorkspaceMode::enabled($access->project->workspace_id),404);
        foreach ($filters as $field=>$info) {
            if (!$request->filled($field)) continue;
            $value=$request->query($field);
            $ids=is_string($value)?array_unique(explode(',',$value)):[];
            if (!$ids || count($ids)>100 || array_filter($ids,fn($id)=>!Str::isUuid($id))) {
                ProjectAccess::reject([$field=>['属性IDが不正です。']],400);
            }
            if ($field==='type_ids') {
                $query->whereIn('i.type_id',ProjectAttributes::types($access)->select('t.id')->whereIn('t.id',$ids));
            } else {
                $query->whereIn('i.id',self::links($info)->where('a.project_id',$access->project->id)->whereIn('a.id',$ids)->select('j.issue_id'));
            }
        }
    }
}
