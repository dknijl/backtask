<?php

namespace App\Personal;

use App\Backtask\IssueAttributes;
use App\Backtask\WorkspaceMode;
use App\WorkItems\CommentContent;
use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectCollection;
use App\WorkItems\WorkItemRead;
use App\WorkItems\WorkItemWrite;
use App\WorkItems\WorkItemDescription;
use App\Webhooks\DomainWebhooks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class Drafts
{
    private const LINKS = ['assignee_ids' => ['assignees','assignee_id'], 'label_ids' => ['labels','label_id'],
        'module_ids' => ['modules','module_id'], 'cycle_id' => ['cycles','cycle_id']];

    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceData::current($request, !$request->isMethodSafe());
            $rows = $scope->own('draft_issues','created_by_id')->where(fn ($q) => $q->whereNull('project_id')
                ->orWhereIn('project_id', $scope->projects()->select('p.id')));
            $id = $request->route('record');
            $old = $id ? (clone $rows)->where('id',$id)->firstOrFail() : null;
            if ($request->isMethodSafe()) {
                if ($old) {
                    return response()->json($this->resource($old));
                }
                return ProjectCollection::page($request, $rows->orderByDesc('created_at')->orderBy('id'), $this->resource(...));
            }
            $project = $request->input('project_id', $old?->project_id);
            if ($project !== null) {
                abort_unless(is_string($project) && Str::isUuid($project), 400);
                abort_unless($scope->workspace->role >= 15 && $scope->projects()->where('pm.role','>=',15)->where('p.id',$project)->exists(), 403);
            }
            if ($old?->project_id && $project !== $old->project_id) {
                ProjectAccess::reject(['project_id' => ['A saved draft belongs to its original project.']], 400);
            }
            if ($request->routeIs('personal.publish')) {
                abort_unless($project, 400);
                $draft = $this->resource($old);
                $route = clone $request->route();
                $route->setParameter('project', $project);
                $create = clone $request;
                $create->setRouteResolver(fn () => $route);
                $issueFields = ['name','description_html','priority','start_date','target_date','state_id','assignee_ids','label_ids','notify_ids','category_ids','version_ids','milestone_ids','custom_fields'];
                $publishFields=array_intersect_key(array_replace($draft, $request->all()), array_flip($issueFields));
                if (!empty($draft['type_id']) && WorkspaceMode::enabled($scope->workspace->id)) $publishFields['type_id']=$draft['type_id'];
                $create->replace($publishFields);
                $extras = array_intersect_key(array_replace($draft,$request->all()),array_flip(['parent_id','estimate_point_id','type_id']));
                $this->references($scope, $extras, $project);
                $issue = app(WorkItemWrite::class)->save($create, beforeSnapshot: function ($issue, $access) use ($scope,$draft,$project,$request,$id,$extras) {
                    $source = $scope->own('draft_issues','created_by_id')->where('id',$id);
                    $values = array_filter($extras, fn ($value) => $value !== null);
                    if (!$request->has('description_html') || $request->input('description_html') === $draft['description_html']) {
                        $values['description_binary'] = (clone $source)->select('description_binary');
                        $values['description_json'] = (clone $source)->select('description_json');
                    } elseif ($draft['description_binary'] !== null || (array) $draft['description_json']) {
                        ProjectAccess::reject(['description_html'=>['Save the rich-text draft before publishing changes.']],409);
                    }
                    if ($values) {
                        DB::table('issues')->where('workspace_id',$scope->workspace->id)->where('project_id',$project)->where('id',$issue)->update($values);
                    }
                    $this->publishLinks($scope, $draft, $project, $issue, $request, $access);
                    DB::table('file_assets')->where('workspace_id',$scope->workspace->id)->where('draft_issue_id',$id)
                        ->where(fn ($q) => $q->whereNull('project_id')->orWhere('project_id',$project))
                        ->update(['issue_id'=>$issue,'draft_issue_id'=>null,'project_id'=>$project,'entity_type'=>DB::raw("CASE WHEN entity_type='DRAFT_ISSUE_ATTACHMENT' THEN 'ISSUE_ATTACHMENT' ELSE 'ISSUE_DESCRIPTION' END")]);
                    $this->retire($scope, $id);
                });
                return response()->json(WorkItemRead::resource($issue,false),201);
            }
            if ($request->isMethod('DELETE')) {
                $this->retire($scope, $id);
                return response()->noContent();
            }
            $v = Validator::make($request->all(), ['name'=>'nullable|string|max:255','description_html'=>'nullable|string|max:1048576','description_json'=>'array','description_binary'=>'nullable|string|max:1398104',
                'priority'=>'in:none,urgent,high,medium,low','sort_order'=>'numeric','state_id'=>'nullable|uuid',
                'start_date'=>'nullable|date_format:Y-m-d','target_date'=>'nullable|date_format:Y-m-d','project_id'=>'nullable|uuid',
                'parent_id'=>'nullable|uuid','estimate_point_id'=>'nullable|uuid','type_id'=>'nullable|uuid','cycle_id'=>'nullable|uuid',
                'module_ids'=>'array|list','module_ids.*'=>'uuid|distinct','assignee_ids'=>'array|list','assignee_ids.*'=>'uuid|distinct',
                'notify_ids'=>'sometimes|array|list|max:100','notify_ids.*'=>'uuid|distinct','attachment_ids'=>'sometimes|array|list|max:100','attachment_ids.*'=>'uuid|distinct','label_ids'=>'array|list','label_ids.*'=>'uuid|distinct','custom_fields'=>'sometimes|array|max:150','custom_fields.*'=>'nullable','category_ids'=>'array|list','category_ids.*'=>'uuid|distinct',
                'version_ids'=>'array|list','version_ids.*'=>'uuid|distinct','milestone_ids'=>'array|list','milestone_ids.*'=>'uuid|distinct']);
            if ($v->fails()) {
                ProjectAccess::reject($v->errors()->toArray(), 400);
            }
            $data = $v->validated();
            $attachments=$data['attachment_ids']??[];
            $recipients=$data['notify_ids']??null;
            unset($data['attachment_ids'],$data['notify_ids']);
            $attributes=IssueAttributes::extract($data);
            $custom=$data['custom_fields']??null;
            unset($data['custom_fields']);
            $this->references($scope, $data, $project);
            $links = array_intersect_key($data,self::LINKS);
            $data = array_diff_key($data,self::LINKS);
            if ($old && array_key_exists('description_html',$data) && $data['description_html'] !== $old->description_html
                && !app(WorkItemDescription::class)->canEdit($old) && (!array_key_exists('description_binary',$data) || !isset($data['description_json']))) {
                ProjectAccess::reject(['description_html'=>['This draft requires its rich-text snapshot.']],409);
            }
            $hasBinary = array_key_exists('description_binary',$data);
            $binary = $data['description_binary'] ?? null;
            if ($binary !== null) {
                abort_unless(base64_decode($binary,true) !== false,400);
            }
            unset($data['description_binary']);
            if (array_key_exists('description_html',$data)) {
                $render = app(CommentContent::class)->render($data['description_html'] ?? '');
                $data['description_html'] = $render['comment_html'];
                $data['description_stripped'] = $render['comment_stripped'];
            }
            if (isset($data['description_json'])) {
                $data['description_json'] = json_encode((object) $data['description_json']);
            }
            if (!$old) {
                $id = (string) Str::uuid();
                DB::table('draft_issues')->insert($data + ['workspace_id'=>$scope->workspace->id,'id'=>$id,'created_by_id'=>$scope->actor,
                    'created_at'=>now(),'updated_at'=>now(),'priority'=>'none','sort_order'=>65535,'description_html'=>'<p></p>','description_json'=>'{}']);
            } else {
                (clone $rows)->where('id',$id)->update($data+['updated_by_id'=>$scope->actor,'updated_at'=>now()]);
            }
            if ($recipients !== null) {
                if ($recipients) {
                    $members = DB::table('project_members as pm')->join('workspace_members as wm',fn($j)=>$j->on('wm.workspace_id','=','pm.workspace_id')->on('wm.member_id','=','pm.member_id'))
                        ->join('users as u','u.id','=','pm.member_id')->where('pm.project_id',$project)->where('pm.workspace_id',$scope->workspace->id)
                        ->where('pm.is_active',true)->where('wm.is_active',true)->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')
                        ->whereIn('pm.role',[15,20])->whereIn('wm.role',[15,20])->where('u.is_active',true)->where('u.is_bot',false)->whereIn('pm.member_id',$recipients);
                    abort_unless($members->distinct()->count('pm.member_id')===count($recipients),400);
                }
                DB::table('native_draft_recipients')->where('draft_id',$id)->delete();
                foreach ($recipients as $person) DB::table('native_draft_recipients')->insert(['draft_id'=>$id,'user_id'=>$person]);
            }
            if ($attachments){
                abort_unless($project,400);
                \App\WorkItems\CreationAttachments::bind(ProjectAccess::resolve($request,true,projectId:$project),$id,$attachments,true);
            }
            if ($hasBinary) {
                $value = DB::connection()->getDriverName() === 'sqlite' ? "cast(decode(?, 'base64') as blob)" : "decode(?, 'base64')";
                DB::update("update draft_issues set description_binary = $value where id = ? and workspace_id = ? and created_by_id = ?",[$binary,$id,$scope->workspace->id,$scope->actor]);
            }
            if ($custom!==null) {
                abort_unless($project && WorkspaceMode::enabled($scope->workspace->id),404);
                \App\Backtask\CustomFields::assign(ProjectAccess::resolve($request,true,projectId:$project),'draft',$id,$data['type_id']??$old?->type_id,$custom,false);
            }
            if ($attributes) {
                abort_unless($project && WorkspaceMode::enabled($scope->workspace->id),404);
                IssueAttributes::assign(ProjectAccess::resolve($request,true,projectId:$project),$id,$attributes,true);
            }
            foreach ($links as $field => $ids) {
                $this->setLinks($scope, $id, $project, $field, $field === 'cycle_id' ? array_filter([$ids]) : $ids);
            }
            return response()->json($this->resource($rows->where('id',$id)->firstOrFail()),$old ? 200 : 201);
        }, 3);
    }

    private function references(WorkspaceData $scope, array $data, ?string $project): void
    {
        foreach (['state_id'=>'states','parent_id'=>'issues','estimate_point_id'=>'estimate_points','type_id'=>'issue_types'] as $field => $table) {
            if (!isset($data[$field])) {
                continue;
            }
            abort_unless(is_string($data[$field]) && Str::isUuid($data[$field]) && $project,400);
            $valid = $table === 'issue_types'
                ? DB::table('project_issue_types')->where('project_id',$project)->where('workspace_id',$scope->workspace->id)->whereNull('deleted_at')->where('issue_type_id',$data[$field])
                : $scope->projectRows($table)->where('project_id',$project)->where('id',$data[$field]);
            abort_unless($valid->exists(),400);
        }
    }

    private function resource(object $row): array
    {
        $data = (array) $row;
        $data['notify_ids'] = DB::table('native_draft_recipients')->where('draft_id',$row->id)->orderBy('user_id')->pluck('user_id')->all();
        $binary = $row->description_binary;
        $data['description_binary'] = $binary === null ? null : base64_encode(is_resource($binary) ? stream_get_contents($binary) : $binary);
        $data['description_json'] = json_decode($row->description_json);
        foreach (self::LINKS as $field => [$table,$target]) {
            $ids = DB::table('draft_issue_'.$table)->where('workspace_id',$row->workspace_id)->where('draft_issue_id',$row->id)
                ->where('project_id',$row->project_id)->whereNull('deleted_at')->pluck($target);
            $data[$field] = $field === 'cycle_id' ? $ids->first() : $ids->all();
        }
        return $data+($row->project_id && WorkspaceMode::enabled($row->workspace_id)?IssueAttributes::draft($row)+['custom_fields'=>\App\Backtask\CustomFields::values('draft',$row->id)]:[]);
    }

    private function setLinks(WorkspaceData $scope, string $id, ?string $project, string $field, array $ids): void
    {
        [$table,$target] = self::LINKS[$field];
        if ($ids) {
            abort_unless($project,400);
            $valid = $table === 'assignees'
                ? DB::table('project_members as pm')->join('workspace_members as wm', fn ($j) => $j->on('wm.workspace_id','=','pm.workspace_id')->on('wm.member_id','=','pm.member_id'))
                    ->join('users as u','u.id','=','pm.member_id')->where('u.is_active',true)->where('pm.workspace_id',$scope->workspace->id)->where('pm.project_id',$project)
                    ->where('pm.is_active',true)->whereIn('pm.role',[15,20])->whereIn('wm.role',[15,20])->where('u.is_bot',false)->whereNull('pm.deleted_at')->where('wm.is_active',true)->whereNull('wm.deleted_at')->whereIn('pm.member_id',$ids)
                : $scope->projectRows($table)->where('project_id',$project)->whereIn('id',$ids);
            abort_unless($valid->count() === count($ids),400);
        }
        $where = ['workspace_id'=>$scope->workspace->id,'project_id'=>$project,'draft_issue_id'=>$id];
        DB::table('draft_issue_'.$table)->where($where)->whereNull('deleted_at')->update(['deleted_at'=>now()->format('Y-m-d H:i:s.uP')]);
        foreach ($ids as $value) {
            DB::table('draft_issue_'.$table)->insert($where+['id'=>(string) Str::uuid(),$target=>$value,'created_by_id'=>$scope->actor,'created_at'=>now(),'updated_at'=>now()]);
        }
    }

    private function publishLinks(WorkspaceData $scope, array $draft, string $project, string $issue, Request $request, ProjectAccess $access): void
    {
        foreach (['cycle_id'=>['cycles','cycle_issues','cycle_id'], 'module_ids'=>['modules','module_issues','module_id']] as $field => [$table,$link,$target]) {
            $ids = $request->input($field, $draft[$field]);
            $ids = $field === 'cycle_id' ? array_filter([$ids]) : $ids;
            abort_unless(is_array($ids) && collect($ids)->every(fn ($id) => is_string($id) && Str::isUuid($id)),400);
            abort_unless($scope->projectRows($table)->where('project_id',$project)->whereIn('id',$ids)->count() === count($ids),400);
            foreach ($ids as $value) {
                $linkId = (string) Str::uuid();
                DB::table($link)->insert(['id'=>$linkId,'workspace_id'=>$scope->workspace->id,'project_id'=>$project,
                    $target=>$value,'issue_id'=>$issue,'created_by_id'=>$scope->actor,'created_at'=>now(),'updated_at'=>now()]);
                DomainWebhooks::record($access,$field === 'cycle_id' ? 'cycle_issue' : 'module_issue',$linkId,'created');
            }
        }
    }

    private function retire(WorkspaceData $scope,string $id): void
    {
        DB::table('native_draft_recipients')->where('draft_id',$id)->delete();
        DB::table('backtask_custom_draft_values')->where('draft_id',$id)->delete();
        foreach (['categories','versions'] as $kind) { DB::table('backtask_draft_'.$kind)->where('draft_id',$id)->delete(); }
        $deleted = ['deleted_at'=>now()->format('Y-m-d H:i:s.uP')];
        $scope->own('draft_issues','created_by_id')->where('id',$id)->update($deleted);
        foreach (self::LINKS as [$table]) {
            DB::table('draft_issue_'.$table)->where('workspace_id',$scope->workspace->id)->where('draft_issue_id',$id)->whereNull('deleted_at')->update($deleted);
        }
    }
}
