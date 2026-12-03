<?php

namespace App\Workspaces;

use App\Auth\MemberSession;
use App\Personal\WorkspaceData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ProjectDiscovery
{
    public function last(MemberSession $session): Response
    {
        $user = $session->user();
        abort_unless($user,401);
        $id = DB::table('profiles')->where('user_id',$user->id)->value('last_workspace_id');
        $workspace = $id ? Workspaces::visibleTo($user)->where('w.id',$id)->first() : null;
        if (!$workspace) {
            return response()->json(['project_details'=>[],'workspace_details'=>(object) []]);
        }
        $scope = new WorkspaceData($workspace,$user->id);
        $projects = $scope->projects()->select('p.*')->get()->keyBy('id');
        $rows = DB::table('project_members')->where('workspace_id',$id)->where('member_id',$user->id)->where('is_active',true)->whereNull('deleted_at')
            ->whereIn('project_id',$projects->keys())->orderBy('created_at')->get();
        $team = Workspaces::resource($workspace);
        $member = ['id'=>$user->id,'first_name'=>$user->first_name,'last_name'=>$user->last_name,'display_name'=>$user->display_name,'avatar_url'=>$user->avatar_asset_id ? '/api/assets/v2/static/'.$user->avatar_asset_id.'/' : $user->avatar];
        $memberships = $rows->map(function ($row) use ($projects,$team,$member,$workspace) {
            $data = WorkspaceData::resource($row,['view_props','preferences','default_props'],['created_by','updated_by']);
            unset($data['workspace_id'],$data['member_id'],$data['project_id']);
            $data['role'] = $workspace->role === 5 ? 5 : (int) $row->role;
            return $data + ['member'=>$member,'project'=>Projects::serialized($projects[$row->project_id]),'workspace'=>$team];
        });
        return response()->json(['project_details'=>$memberships,'workspace_details'=>$team]);
    }

    public function identifiers(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceData::current($request,!$request->isMethodSafe());
            abort_if((int) $scope->workspace->role < 15,403);
            $name = $request->input('name');
            abort_unless(is_string($name) && trim($name) !== '',400,'Name is required');
            $name = strtoupper(trim($name));
            $rows = DB::table('project_identifiers')->where('workspace_id',$scope->workspace->id)->where('name',$name)->whereNull('deleted_at');
            if ($request->isMethodSafe()) {
                $count = (clone $rows)->count();
                if ((int) $scope->workspace->role !== 20) {
                    $rows->whereIn('project_id',$scope->projects()->select('p.id'));
                }
                return response()->json(['exists'=>$count,'identifiers'=>$rows->get(['id','name','project_id as project'])]);
            }
            abort_if(DB::table('projects')->where('workspace_id',$scope->workspace->id)->where('identifier',$name)->whereNull('deleted_at')->exists(),400,'Cannot delete an identifier of an existing project');
            if ((int) $scope->workspace->role !== 20) {
                $rows->whereIn('project_id',$scope->projects()->where('pm.role',20)->select('p.id'));
            }
            $rows->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$scope->actor]);
            return response()->noContent();
        },3);
    }
}
