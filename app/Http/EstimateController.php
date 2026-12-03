<?php

namespace App\Http;

use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class EstimateController
{
    public function point(Request $request): JsonResponse
    {
        return DB::transaction(function() use($request){
            $access=ProjectAccess::resolve($request,true);
            abort_unless($access->project->role>=15,403);
            $keys=['project_id'=>$access->project->id,'workspace_id'=>$access->project->workspace_id];
            $estimate=DB::table('estimates')->where($keys)->where('id',$request->route('estimate'))->whereNull('deleted_at')->firstOrFail();
            $points=DB::table('estimate_points')->where($keys)->where('estimate_id',$estimate->id)->whereNull('deleted_at');
            $id=$request->route('point');$row=$id?(clone $points)->where('id',$id)->lockForUpdate()->firstOrFail():null;
            $stamp=['updated_at'=>now(),'updated_by_id'=>$access->actor];
            if($request->isMethod('DELETE')){
                $replacement=$request->validate(['new_estimate_id'=>'nullable|uuid'])['new_estimate_id']??null;
                if($replacement)abort_unless($replacement!==$id && (clone $points)->where('id',$replacement)->exists(),400);
                DB::table('issues')->where($keys)->where('estimate_point_id',$id)->update($stamp+['estimate_point_id'=>$replacement]);
                $affected=(clone $points)->where('key','>',$row->key)->orderBy('key')->get();
                (clone $points)->where('id',$id)->update($stamp+['deleted_at'=>now()]);
                foreach($affected as $next){$next->key--; (clone $points)->where('id',$next->id)->update($stamp+['key'=>$next->key]);}
                return response()->json($affected);
            }
            $presence=$row?'sometimes':'required';
            $input=$request->validate(['key'=>$presence.'|integer|min:0','value'=>$presence.'|string|max:20','description'=>'sometimes|nullable|string']);
            if(isset($input['value']) && $estimate->type==='points')abort_unless(is_numeric($input['value']) && (float)$input['value']>=0 && is_finite((float)$input['value']),400);
            if(isset($input['key']))abort_if((clone $points)->where('key',$input['key'])->when($id,fn($q)=>$q->where('id','!=',$id))->exists(),409);
            if(!$row){
                $id=(string)Str::uuid();
                DB::table('estimate_points')->insert($input+$keys+$stamp+['id'=>$id,'estimate_id'=>$estimate->id,'description'=>'','created_at'=>now(),'created_by_id'=>$access->actor]);
            } else (clone $points)->where('id',$id)->update($input+$stamp);
            return response()->json((clone $points)->where('id',$id)->firstOrFail());
        },3);
    }

    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request, !$request->isMethodSafe());
            $scope = ['workspace_id' => $access->project->workspace_id, 'project_id' => $access->project->id];
            $systems = DB::table('estimates')->where($scope)->whereNull('deleted_at');
            $points = DB::table('estimate_points')->where($scope)->whereNull('deleted_at')->orderBy('key');
            $id = $request->route('estimate');
            if ($request->isMethodSafe()) {
                if ($request->routeIs('web.active-estimate')) {
                    abort_if($access->project->role < 15, 403);
                    $selected = DB::table('projects')->where('id', $access->project->id)->value('estimate_id');
                    return response()->json($points->where('estimate_id', $selected)->get());
                }
                $groups = $points->get()->groupBy('estimate_id');
                $rows = $systems->when($id, fn ($q) => $q->where('id', $id))->orderBy('name')->get();
                foreach ($rows as $system) {
                    $system->points = $groups->get($system->id, []);
                }
                abort_if($id && $rows->isEmpty(), 404);
                return response()->json($id ? $rows->first() : $rows);
            }
            abort_unless($access->project->role === 20 || $access->project->workspace_role === 20, 403);
            $now = now();
            $audit = ['updated_at' => $now, 'updated_by_id' => $access->actor];
            if ($id) {
                $systems->where('id', $id)->firstOrFail();
                if ($request->isMethod('DELETE')) {
                    $systems->update($audit + ['deleted_at' => $now]);
                    $points->where('estimate_id', $id)->update($audit + ['deleted_at' => $now]);
                    DB::table('projects')->where('id', $scope['project_id'])->where('estimate_id', $id)->update(['estimate_id' => null]);
                    return response()->noContent();
                }
            }
            $data = Validator::make($request->all(), ['estimate.name' => 'required|string|max:255', 'estimate.type' => 'required|in:categories,points',
                'estimate_points' => 'required|array|list|min:1|max:100', 'estimate_points.*.key' => 'required|integer|distinct|min:0',
                'estimate_points.*.value' => 'required|string|max:20|distinct', 'estimate_points.*.description' => 'nullable|string',
                'estimate_points.*.id' => 'sometimes|uuid|distinct'])->validate();
            if ($data['estimate']['type'] === 'points') {
                foreach ($data['estimate_points'] as $point) {
                    abort_unless(is_numeric($point['value']) && (float) $point['value'] >= 0 && is_finite((float) $point['value']), 400);
                }
            }
            abort_if(DB::table('estimates')->where($scope)->whereNull('deleted_at')->where('name', $data['estimate']['name'])
                ->when($id, fn ($q) => $q->where('id', '!=', $id))->exists(), 400);
            $create = $audit + $scope + ['created_at' => $now, 'created_by_id' => $access->actor];
            if ($id) {
                $systems->update($audit + $data['estimate']);
            } else {
                $id = (string) Str::uuid();
                DB::table('estimates')->insert($create + $data['estimate'] + ['id' => $id, 'description' => '', 'last_used' => false]);
            }
            $seen = [];
            foreach ($data['estimate_points'] as $point) {
                $values = ['value' => $point['value'], 'key' => $point['key'], 'description' => $point['description'] ?? ''];
                if ($pointId = $point['id'] ?? null) {
                    $exists = (clone $points)->where('estimate_id', $id)->where('id', $pointId);
                    $exists->firstOrFail();
                    $exists->update($audit + $values);
                } else {
                    $pointId = (string) Str::uuid();
                    DB::table('estimate_points')->insert($values + $create + ['id' => $pointId, 'estimate_id' => $id]);
                }
                $seen[] = $pointId;
            }
            $points->where('estimate_id', $id);
            (clone $points)->whereNotIn('id', $seen)->update($audit + ['deleted_at' => $now]);
            $row = DB::table('estimates')->where('id', $id)->first();
            $row->points = $points->get();
            return response()->json($row);
        }, 3);
    }
}
