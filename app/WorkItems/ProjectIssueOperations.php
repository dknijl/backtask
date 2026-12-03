<?php

namespace App\WorkItems;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\InputBag;

final class ProjectIssueOperations
{
    public function selected(Request $request, WorkItemController $items): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $issues = $request->query('issues');
        if (!is_string($issues) || $issues === '') {
            ProjectAccess::reject(['error'=>'Issues are required'],400);
        }
        $ids = array_unique(explode(',', $issues));
        abort_if(count($ids) > 1000 || count(array_filter($ids,Str::isUuid(...))) !== count($ids),400);
        $rows = WorkItemRead::query($access)->whereIn('i.id',$ids);
        $items->filter($request,$access,$rows);
        $result = $rows->orderByDesc('i.created_at')->orderBy('i.id')->get()->map(fn ($row)=>WorkItemRead::resource($row,false));
        return response()->json($result);
    }

    public function dates(Request $request, WorkItemWrite $writer): JsonResponse
    {
        return DB::transaction(function () use ($request,$writer) {
            $access = ProjectAccess::resolve($request,true);
            abort_if((int) $access->project->role < 15,403);
            $data = $request->validate(['updates'=>'present|array|max:1000','updates.*'=>'array:id,start_date,target_date',
                'updates.*.id'=>'required|uuid|distinct','updates.*.start_date'=>'nullable|date_format:Y-m-d','updates.*.target_date'=>'nullable|date_format:Y-m-d']);
            $visible = WorkItemRead::query($access)->whereIn('i.id',array_column($data['updates'],'id'))->select('i.id')->pluck('i.id')->flip();
            foreach ($data['updates'] as $update) {
                $id = $update['id'];
                unset($update['id']);
                $dates = array_filter($update,fn ($value)=>$value !== null);
                if (!$visible->has($id) || !$dates) {
                    continue;
                }
                $edit = clone $request;
                $route = clone $request->route();
                $route->setParameter('issue',$id);
                $edit->setRouteResolver(fn ()=>$route);
                $edit->setJson(new InputBag($dates));
                $edit->replace($dates);
                $writer->save($edit);
            }
            return response()->json(['message'=>'Issues updated successfully']);
        },3);
    }
}
