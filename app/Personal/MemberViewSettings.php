<?php

namespace App\Personal;

use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class MemberViewSettings
{
    public function workspace(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceData::current($request, true);
            $data = $request->validate(['view_props'=>'sometimes|array']);
            $scope->own('workspace_members','member_id')->where('is_active',true)->update([
                'view_props'=>json_encode((object) ($data['view_props'] ?? []), JSON_THROW_ON_ERROR),
                'updated_at'=>now(),'updated_by_id'=>$scope->actor]);
            return response()->noContent();
        }, 3);
    }

    public function project(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request, !$request->isMethodSafe());
            $rows = DB::table('project_members')->where('workspace_id',$access->project->workspace_id)
                ->where('project_id',$access->project->id)->where('member_id',$access->actor)->where('is_active',true)->whereNull('deleted_at');
            $row = (clone $rows)->firstOrFail();
            if ($member = $request->route('member')) {
                abort_unless($member === $access->actor, 403);
                $preferences = json_decode($row->preferences,true,flags: JSON_THROW_ON_ERROR);
                if ($request->isMethodSafe()) {
                    return response()->json(['preferences'=>(object) $preferences,'workspace_id'=>$row->workspace_id,'project_id'=>$row->project_id,'member_id'=>$row->member_id]);
                }
                $merged = (object) array_replace($preferences, $request->except(['csrfmiddlewaretoken']));
                $rows->update(['preferences'=>json_encode($merged, JSON_THROW_ON_ERROR),'updated_at'=>now(),'updated_by_id'=>$access->actor]);
                return response()->json(['preferences'=>$merged]);
            }
            $data = $request->validate(['view_props'=>'sometimes|array','default_props'=>'sometimes|array','preferences'=>'sometimes|array','sort_order'=>'sometimes|numeric']);
            foreach (['view_props','default_props','preferences'] as $field) {
                if (isset($data[$field])) {
                    $data[$field] = json_encode((object) $data[$field], JSON_THROW_ON_ERROR);
                }
            }
            $rows->update($data + ['updated_at'=>now(),'updated_by_id'=>$access->actor]);
            return response()->noContent();
        }, 3);
    }

    public function roster(Request $request): Response
    {
        $scope = WorkspaceData::current($request);
        $rows = DB::table('project_members as pm')->join('workspace_members as wm', fn ($q) => $q->on('wm.member_id','=','pm.member_id')->on('wm.workspace_id','=','pm.workspace_id'))
            ->join('users as u','u.id','=','pm.member_id')->where('u.is_active',true)->where('wm.is_active',true)->where('pm.is_active',true)
            ->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')->whereIn('pm.role',[5,15,20])->whereIn('wm.role',[5,15,20])
            ->where('pm.workspace_id',$scope->workspace->id)->whereIn('pm.project_id',$scope->projects()->select('p.id'))
            ->orderBy('pm.created_at')->orderBy('pm.id')->get(['pm.project_id','pm.id','pm.member_id as member','pm.role as original_role','pm.created_at','wm.role as workspace_role']);
        $grouped = [];
        foreach ($rows as $row) {
            $project = $row->project_id;
            $row->role = (int) $row->workspace_role === 5 ? 5 : (int) $row->original_role;
            unset($row->workspace_role, $row->project_id);
            $grouped[$project][] = $row;
        }
        return response()->json((object) $grouped);
    }
}
