<?php

namespace App\Backtask;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class ProjectDisplay
{
    public const DEFAULTS=['accent'=>null,'wiki_tree'=>true,'wiki_images'=>true,'parent_issues'=>true,'gantt'=>true,'shared_files'=>true];

    public static function get(string $project): array
    {
        $values=DB::table('backtask_project_display')->where('project_id',$project)->first();
        $result=self::DEFAULTS;
        if ($values) foreach ($result as $field=>$value) $result[$field]=$field==='accent'?$values->accent:(bool)$values->$field;
        return $result;
    }

    public static function save(string $project,array $input): array
    {
        abort_if(array_diff_key($input,self::DEFAULTS),422);
        $rules=array_fill_keys(array_keys(self::DEFAULTS),'sometimes|boolean');
        $rules['accent']=['sometimes','nullable','regex:/^#[a-fA-F0-9]{6}$/D'];
        $data=Validator::make($input,$rules)->validate();
        if ($data) DB::table('backtask_project_display')->updateOrInsert(['project_id'=>$project],$data);
        return self::get($project);
    }

    public function handle(Request $request): JsonResponse
    {
        if ($request->isMethodSafe()) return response()->json(self::get(ProjectAttributes::access($request)->project->id));
        return DB::transaction(function() use($request){
            $access=ProjectAttributes::access($request,true);
            abort_unless($access->project->role===20,403);
            return response()->json(self::save($access->project->id,$request->except(['csrfmiddlewaretoken','_token'])));
        });
    }
}
