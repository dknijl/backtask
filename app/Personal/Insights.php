<?php

namespace App\Personal;

use App\WorkItems\ProjectCollection;
use App\Workspaces\ExternalMember;
use App\Workspaces\Workspaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\WorkItems\WorkItemRead;

final class Insights
{
    public function profile(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $id = $request->route('person');
        $user = Workspaces::members($scope->workspace->id)->join('users as u','u.id','=','member_id')
            ->where('u.id',$id)->where('u.is_active',true)->select('u.*','workspace_members.role')->first();
        $action = $request->route('kind');
        if (!$user) {
            abort_unless($action === 'user-profile' && DepartedMember::visible($scope->workspace, $id), 404);
            return response()->json(['user_data'=>['id'=>$id, 'is_active'=>false], 'project_data'=>[]]);
        }
        $tasks = $scope->issues();
        $links = fn ($table,$column) => DB::table($table)->where('workspace_id',$scope->workspace->id)->where($column,$id)
            ->whereNull('deleted_at')->select('issue_id');
        $assigned = $links('issue_assignees','assignee_id');
        $subscribed = $links('issue_subscribers','subscriber_id');
        if ($action === 'user-profile') {
            $person = ExternalMember::user($user, $scope->workspace->role >= 15 || $id === $scope->actor);
            $person += ['date_joined'=>$user->date_joined,'user_timezone'=>$user->user_timezone,'cover_image_url'=>$user->cover_image_asset_id
                ? '/api/assets/v2/static/'.$user->cover_image_asset_id.'/' : $user->cover_image];
            $projects = $scope->projects()->whereIn('p.id', DB::table('project_members')->where('workspace_id',$scope->workspace->id)
                ->where('member_id',$id)->where('is_active',true)->whereNull('deleted_at')->select('project_id'))
                ->orderBy('p.name')->get(['p.id','p.name','p.identifier','p.logo_props']);
            foreach ($projects as $p) {
                $p->logo_props = json_decode($p->logo_props);
                $p->created_issues = (clone $tasks)->where('p.id',$p->id)->where('i.created_by_id',$id)->count();
                $p->assigned_issues = (clone $tasks)->where('p.id',$p->id)->whereIn('i.id',$assigned)->count();
            }
            return response()->json(['user_data'=>$person, 'project_data'=>$projects]);
        }
        if ($action === 'user-activity') {
            $q = $scope->projectRows('issue_activities')->where('actor_id',$id)->whereIn('issue_id',(clone $tasks)->select('i.id'))
                ->where(fn ($q) => $q->whereNull('field')->orWhereNotIn('field',['comment','vote','reaction','draft']))
                ->orderByDesc('created_at')->orderBy('id');
            $actor = ExternalMember::user($user, false);
            return ProjectCollection::page($request, $q, function ($r) use ($actor, $scope, $tasks) {
                $issue = (clone $tasks)->where('i.id', $r->issue_id)
                    ->first(['i.id', 'i.name', 'i.sequence_id', 'i.project_id', 'p.name as project_name', 'p.identifier']);
                return WorkspaceData::resource($r, [], ['actor','workspace','project','issue','created_by','updated_by']) + [
                    'actor_detail' => $actor,
                    'issue_detail' => ['id'=>$issue->id, 'name'=>$issue->name, 'sequence_id'=>$issue->sequence_id, 'project_id'=>$issue->project_id],
                    'project_detail' => ['id'=>$issue->project_id,'name'=>$issue->project_name,'identifier'=>$issue->identifier],
                    'workspace_detail' => ['id'=>$scope->workspace->id,'slug'=>$scope->workspace->slug,'name'=>$scope->workspace->name],
                    'source_data' => null,
                ];
            });
        }
        if ($action === 'user-issues') {
            $type = $request->query('type');
            foreach (['assignees'=>'assigned','created_by'=>'created','subscriber'=>'subscribed','subscribers'=>'subscribed'] as $field => $view) {
                if ($request->filled($field)) {
                    abort_unless($request->query($field) === $id, 400);
                    $type = $view;
                }
            }
            abort_unless(in_array($type,[null,'assigned','created','subscribed'],true),400);
            $tasks->where(function ($q) use ($type,$id,$assigned,$subscribed) {
                $q->whereRaw('1=0');
                if (!$type || $type === 'assigned') $q->orWhereIn('i.id',$assigned);
                if (!$type || $type === 'created') $q->orWhere('i.created_by_id',$id);
                if (!$type || $type === 'subscribed') $q->orWhereIn('i.id',$subscribed);
            });
            $visible = fn ($query, $alias) => $query->whereIn($alias.'.id', $scope->issues()->select('i.id'));
            $issues = WorkItemRead::inWorkspace($scope->workspace->id, relatedVisibility: $visible)
                ->join('projects as p','p.id','=','i.project_id')->whereIn('i.id',$tasks->select('i.id'))
                ->addSelect('p.identifier', 'p.name as project_name', 's.name as state_name', 's.color as state_color');
            return ProfileIssues::page($request, $scope, $issues);
        }
        $mine = (clone $tasks)->whereIn('i.id',$assigned);
        $state = (clone $mine)->groupBy('s.group')->select('s.group as state_group')->selectRaw('count(*) as state_count')->get();
        $priority = (clone $mine)->groupBy('i.priority')->select('i.priority')->selectRaw('count(*) as priority_count')->get();
        $cycles = $scope->projectRows('cycles')->whereIn('id', DB::table('cycle_issues')->where('workspace_id',$scope->workspace->id)
            ->whereNull('deleted_at')->whereIn('issue_id',(clone $mine)->select('i.id'))->select('cycle_id'))->whereNull('archived_at');
        return response()->json(['state_distribution'=>$state, 'priority_distribution'=>$priority, 'created_issues'=>(clone $tasks)->where('i.created_by_id',$id)->count(),
            'assigned_issues'=>(clone $mine)->count(), 'completed_issues'=>(clone $mine)->where('s.group','completed')->count(),
            'pending_issues'=>(clone $mine)->whereNotIn('s.group',['completed','cancelled'])->count(),
            'subscribed_issues'=>(clone $tasks)->whereIn('i.id',$subscribed)->count(),
            'present_cycles'=>(clone $cycles)->where('start_date','<=',now())->where('end_date','>=',now())->get(['id','name','project_id']),
            'upcoming_cycles'=>(clone $cycles)->where('start_date','>',now())->get(['id','name','project_id'])]);
    }

}
