<?php

namespace App\Http;

use App\Personal\WorkspaceData;
use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class IntakeDefinitions
{
    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request,!$request->isMethodSafe());
            abort_if((int) $access->project->role < 15,403);
            $scope = ['project_id'=>$access->project->id,'workspace_id'=>$access->project->workspace_id];
            abort_unless(DB::table('projects')->where('id',$access->project->id)->value('intake_view'),404);
            $rows = DB::table('intakes')->where($scope)->whereNull('deleted_at');
            if ($request->isMethod('DELETE')) {
                $row = (clone $rows)->where('id',$request->route('id'))->firstOrFail();
                abort_if($row->is_default,400,'You cannot delete the default intake');
                $rows->where('id',$row->id)->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$access->actor]);
                return response()->noContent();
            }
            if ($request->isMethod('POST')) {
                $input = $request->validate(['name'=>'required|string|max:255','description'=>'sometimes|string','view_props'=>'sometimes|array','logo_props'=>'sometimes|array']);
                abort_if((clone $rows)->where('name',$input['name'])->exists(),400,'An intake with this name already exists.');
                $id = (string) Str::uuid();
                DB::table('intakes')->insert($scope + ['id'=>$id,'name'=>$input['name'],'description'=>$input['description']??'',
                    'view_props'=>json_encode((object) ($input['view_props']??[]),JSON_THROW_ON_ERROR),'logo_props'=>json_encode((object) ($input['logo_props']??[]),JSON_THROW_ON_ERROR),
                    'is_default'=>false,'created_by_id'=>$access->actor,'created_at'=>now(),'updated_at'=>now()]);
                $rows->where('id',$id);
            }
            $row = $rows->orderByDesc('is_default')->orderBy('name')->firstOrFail();
            $info = WorkspaceData::resource($row,['view_props','logo_props'],['project','workspace','created_by','updated_by']);
            $info['project_detail'] = ['id'=>$access->project->id,'name'=>$access->project->name,'identifier'=>$access->project->identifier];
            $info['is_default'] = (bool) $row->is_default;
            $info['pending_issue_count'] = DB::table('intake_issues')->where($scope)->where('intake_id',$row->id)->where('status',-2)->whereNull('deleted_at')->count();
            return response()->json($info,$request->isMethod('POST') ? 201 : 200);
        },3);
    }
}
