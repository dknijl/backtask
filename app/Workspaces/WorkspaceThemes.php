<?php

namespace App\Workspaces;

use App\Personal\WorkspaceData;
use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class WorkspaceThemes
{
    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceAccess::resolve($request, !$request->isMethodSafe());
            abort_unless((int) $scope->workspace->role === 20, 403);
            $rows = DB::table('workspace_themes')->where('workspace_id',$scope->workspace->id)->whereNull('deleted_at');
            $id = $request->route('id');
            $render = static fn($row) => WorkspaceData::resource($row, ['colors'], ['workspace','actor','created_by','updated_by']);
            if ($request->isMethodSafe()) {
                return response()->json($id ? $render($rows->where('id',$id)->firstOrFail()) : $rows->orderByDesc('created_at')->get()->map($render));
            }
            $audit = ['updated_at'=>now(),'updated_by_id'=>$scope->user->id];
            if ($request->isMethod('DELETE')) {
                abort_unless($rows->where('id',$id)->update($audit + ['deleted_at'=>now()]), 404);
                return response()->noContent();
            }
            $data = $request->validate(['name'=>($id ? 'sometimes|' : '').'required|string|max:300','colors'=>'sometimes|array']);
            if (isset($data['name']) && (clone $rows)->where('name',$data['name'])->when($id,fn ($q)=>$q->where('id','!=',$id))->exists()) {
                ProjectAccess::reject(['name'=>['A workspace theme with this name already exists.']],400);
            }
            if (isset($data['colors'])) {
                $data['colors'] = json_encode((object) $data['colors'], JSON_THROW_ON_ERROR);
            }
            if ($id) {
                abort_unless((clone $rows)->where('id',$id)->update($data + $audit),404);
            } else {
                $id = (string) Str::uuid();
                DB::table('workspace_themes')->insert($data + $audit + ['id'=>$id,'colors'=>'{}','workspace_id'=>$scope->workspace->id,
                    'actor_id'=>$scope->user->id,'created_by_id'=>$scope->user->id,'created_at'=>now()]);
            }
            return response()->json($render($rows->where('id',$id)->firstOrFail()),$request->isMethod('POST') ? 201 : 200);
        }, 3);
    }
}
