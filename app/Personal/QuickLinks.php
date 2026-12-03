<?php

namespace App\Personal;

use App\WorkItems\ProjectAccess;
use App\Pages\ProjectPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class QuickLinks
{
    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceData::current($request, !$request->isMethodSafe());
            $rows = $scope->own('workspace_user_links','owner_id');
            $id = $request->route('record');
            if ($id) {
                $rows->where('id',$id);
                (clone $rows)->firstOrFail();
            }
            $read = fn ($r) => WorkspaceData::resource($r,['metadata'],['owner','workspace','project','created_by','updated_by']);
            if ($request->isMethodSafe()) {
                return response()->json($id ? $read($rows->firstOrFail()) : $rows->orderByDesc('created_at')->get()->map($read));
            }
            if ($request->isMethod('DELETE')) {
                $rows->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$scope->actor]);
                return response()->noContent();
            }
            $v = Validator::make($request->all(),['title'=>'nullable|string|max:255','url'=>($id ? 'sometimes|' : '').'required|url:http,https|max:2048']);
            if ($v->fails()) ProjectAccess::reject($v->errors()->toArray(),400);
            $data = $v->validated();
            if ($id) {
                $rows->update($data+['updated_at'=>now(),'updated_by_id'=>$scope->actor]);
            } else {
                $id = (string) Str::uuid();
                DB::table('workspace_user_links')->insert($data+['id'=>$id,'workspace_id'=>$scope->workspace->id,'owner_id'=>$scope->actor,'metadata'=>'{}',
                    'created_by_id'=>$scope->actor,'created_at'=>now(),'updated_at'=>now()]);
            }
            return response()->json($read($rows->where('id',$id)->firstOrFail()),$request->isMethod('POST') ? 201 : 200);
        },3);
    }

    public function recent(Request $request): Response
    {
        $scope = WorkspaceData::current($request);
        $projects = $scope->projects()->select('p.*','pm.role')->get()->keyBy('id');
        $recent = $scope->own('user_recent_visits','user_id')->whereIn('entity_name',['issue','page','project'])
            ->when($request->filled('entity_name'), fn ($q) => $q->where('entity_name',$request->query('entity_name')))
            ->where(fn ($q) => $q->whereNull('project_id')->orWhereIn('project_id',$projects->keys()))
            ->orderByDesc('visited_at')->limit(20)->get();
        $result = [];
        foreach ($recent as $visit) {
            $project = $projects->get($visit->entity_name === 'project' ? $visit->entity_identifier : $visit->project_id);
            if (!$project) {
                continue;
            }
            if ($scope->workspace->role === 5) {
                $project->role = 5;
            }
            $entity = $this->entity($scope, $project, $visit);
            if ($entity !== null) {
                $result[] = ['id'=>$visit->id,'entity_name'=>$visit->entity_name,'entity_identifier'=>$visit->entity_identifier,
                    'entity_data'=>$entity,'visited_at'=>\Carbon\CarbonImmutable::parse($visit->visited_at, 'UTC')->utc()->toIso8601String()];
            }
        }
        return response()->json($result);
    }

    private function entity(WorkspaceData $scope, object $project, object $visit): ?array
    {
        if ($visit->entity_name === 'project') {
            $members = $scope->projectRows('project_members')->join('users as u','u.id','=','member_id')->where('project_id',$project->id)
                ->where('project_members.is_active',true)->where('u.is_active',true)->where('u.is_bot',false)->pluck('member_id');
            return ['id'=>$project->id,'identifier'=>$project->identifier,'name'=>$project->name,
                'logo_props'=>json_decode($project->logo_props),'project_members'=>$members];
        }
        if ($visit->entity_name === 'page') {
            $page = ProjectPages::visible(new ProjectAccess($project, $scope->actor, false))->where('p.id',$visit->entity_identifier)
                ->whereNull('p.archived_at')->first();
            return $page ? ['id'=>$page->id,'name'=>$page->name,'owned_by'=>$page->owned_by,'logo_props'=>json_decode($page->logo_props),
                'project_id'=>$project->id,'project_identifier'=>$project->identifier] : null;
        }
        $issue = $scope->issues()->where('p.id',$project->id)->where('i.id',$visit->entity_identifier)
            ->first(['i.id','i.name','i.priority','i.state_id as state','i.type_id as type','i.sequence_id']);
        if (!$issue) {
            return null;
        }
        $assignees = $scope->projectRows('issue_assignees')->where('project_id',$project->id)->where('issue_id',$issue->id)->pluck('assignee_id');
        return (array) $issue + ['assignees'=>$assignees,'project_id'=>$project->id,'project_identifier'=>$project->identifier];
    }
}
