<?php

namespace App\WorkItems;

use App\Personal\ActivityInbox;
use App\Views\ViewScope;
use App\Webhooks\DomainWebhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class IssueDetails
{
    private const OPPOSITE = ['blocked_by' => 'blocking', 'duplicate' => 'duplicate', 'relates_to' => 'relates_to',
        'start_before' => 'start_after', 'finish_before' => 'finish_after'];

    public function meta(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $issue = WorkItemRead::one($access, 'id', $request->route('issue'));
        $visible=WorkItemRead::query($access)->select('i.id','i.sequence_id');
        $favorite=DB::table('user_favorites')->where('workspace_id',$access->project->workspace_id)->where('project_id',$access->project->id)
            ->where('entity_type','issue')->where('entity_identifier',$issue->id)->where('user_id',$access->actor)->whereNull('deleted_at')->value('id');
        return response()->json(['sequence_id'=>$issue->sequence_id,'project_identifier'=>$access->project->identifier,'favorite_id'=>$favorite,
            'may_star'=>$access->project->workspace_role>=15,'previous'=>(clone $visible)->where('i.sequence_id','<',$issue->sequence_id)->orderByDesc('i.sequence_id')->first(),
            'next'=>(clone $visible)->where('i.sequence_id','>',$issue->sequence_id)->orderBy('i.sequence_id')->first()],headers:['Cache-Control'=>'private, no-store']);
    }

    public function children(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $id = $request->route('issue');
        WorkItemRead::query($access, null)->where('i.id', $id)->firstOrFail(['i.id']);
        $group = $request->query('group_by');
        $order = $request->query('order_by', '-created_at');
        abort_unless(is_string($order) && in_array(ltrim($order, '-'), ['created_at', 'updated_at', 'start_date', 'target_date', 'sort_order', 'name', 'priority'], true), 400);
        abort_unless($group === null || in_array($group, ['state_id', 'state_group', 'priority', 'assignees__ids', 'created_by', 'project_id'], true), 400);
        $items = WorkItemRead::query($access)->where('i.parent_id', $id)->orderBy('i.'.ltrim($order, '-'), str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('i.id')->get();
        $children = $distribution = [];
        foreach ($items as $item) {
            $child = WorkItemRead::resource($item, false) + ['state_group' => $item->state_group];
            $distribution[$item->state_group][] = $item->id;
            if ($group === null) {
                $children[] = $child;
                continue;
            }
            $keys = $group === 'assignees__ids' ? ($child['assignee_ids'] ?: ['None']) : [$child[$group] ?? 'None'];
            foreach ($keys as $key) {
                $children[$key][] = $child;
            }
        }
        return response()->json(['sub_issues' => $group ? (object) $children : $children, 'state_distribution' => (object) $distribution]);
    }

    public function relations(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $id = $request->route('issue');
        WorkItemRead::query($access, null)->where('i.id', $id)->firstOrFail(['i.id']);
        $opposite = self::OPPOSITE;
        $result = array_fill_keys(array_merge(array_keys($opposite), array_values($opposite)), []);
        $links = DB::table('issue_relations as r')->join('issues as source', 'source.id', '=', 'r.issue_id')
            ->join('issues as destination', 'destination.id', '=', 'r.related_issue_id')->whereColumn('source.workspace_id', 'r.workspace_id')
            ->whereColumn('destination.workspace_id', 'r.workspace_id')->where(fn ($q) => $q
                ->whereColumn('source.project_id', 'r.project_id')->orWhereColumn('destination.project_id', 'r.project_id'))
            ->where('r.workspace_id', $access->project->workspace_id)->whereNull('r.deleted_at')
            ->where(fn ($q) => $q->where('r.issue_id', $id)->orWhere('r.related_issue_id', $id))
            ->whereIn('r.relation_type', array_keys($opposite))->orderByDesc('r.created_at')->get(['r.issue_id', 'r.related_issue_id', 'r.relation_type']);
        $targets = [];
        foreach ($links as $link) {
            $incoming = $link->related_issue_id === $id;
            $kind = $incoming ? $opposite[$link->relation_type] : $link->relation_type;
            $targets[$incoming ? $link->issue_id : $link->related_issue_id][] = $kind;
        }
        if ($targets) {
            $issues = ViewScope::projectWorkspace($access)->issues()->whereIn('i.id', array_keys($targets))->get();
            foreach ($issues as $issue) {
                $fields = array_intersect_key(WorkItemRead::resource($issue, false), array_flip(['id', 'name', 'state_id', 'sort_order',
                    'priority', 'sequence_id', 'project_id', 'label_ids', 'assignee_ids', 'created_at', 'updated_at', 'created_by', 'updated_by']));
                foreach (array_unique($targets[$issue->id]) as $kind) {
                    $result[$kind][] = $access->external ? ['project_id' => $issue->project_id, 'issue_id' => $issue->id] : $fields + ['relation_type' => $kind];
                }
            }
        }
        return response()->json($result);
    }

    public function assignChildren(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $access = $this->writer($request);
            $parent = $request->route('issue');
            $ids = $this->identifiers($request, 'sub_issue_ids');
            IssueParent::validate($access, $parent, $ids);
            $children = WorkItemRead::query($access)->whereIn('i.id', $ids)->get();
            if ($children->count() !== count($ids)) {
                ProjectAccess::reject(['sub_issue_ids' => ['Choose active work items in this project.']], 400);
            }
            $result = $states = [];
            foreach ($children as $child) {
                if ($child->parent_id !== $parent) {
                    DB::table('issues')->where('id', $child->id)->where('workspace_id',$access->project->workspace_id)
                        ->where('project_id',$access->project->id)->update(['parent_id'=>$parent,'updated_at'=>now(),'updated_by_id'=>$access->actor]);
                    self::activity($access, $child->id, 'parent', 'updated', $child->parent_id, $parent, $child->parent_id, $parent);
                    DomainWebhooks::record($access,'issue',$child->id,'updated',['parent'=>[$child->parent_id,$parent]]);
                }
                $item = WorkItemRead::one($access,'id',$child->id);
                $result[] = WorkItemRead::resource($item,false);
                $states[$item->state_group][] = $item->id;
            }
            return response()->json(['sub_issues'=>$result,'state_distribution'=>(object)$states]);
        });
    }

    public function addRelations(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $access = $this->writer($request);
            $id = $request->route('issue');
            $kind = $request->input('relation_type');
            $inverse = array_flip(self::OPPOSITE);
            if (!is_string($kind) || !isset(self::OPPOSITE[$kind]) && !isset($inverse[$kind])) {
                ProjectAccess::reject(['relation_type'=>['Choose a work item relation.']],400);
            }
            $ids = $this->identifiers($request,'issues');
            if (in_array($id,$ids,true)) {
                ProjectAccess::reject(['issues'=>['Choose another work item.']],400);
            }
            $targets = ViewScope::projectWorkspace($access)->issues()->whereIn('i.id',$ids)->orderBy('i.project_id')->orderBy('i.id')->get();
            if ($targets->count() !== count($ids)) {
                ProjectAccess::reject(['issues'=>['Choose active work items you can access.']],400);
            }
            $canonical = isset(self::OPPOSITE[$kind]) ? $kind : $inverse[$kind];
            $result = [];
            foreach ($targets as $target) {
                $this->authorizeRelationTarget($request,$access,$target);
                [$from,$to] = $canonical === $kind ? [$id,$target->id] : [$target->id,$id];
                $existing = $this->pair($access,$id,$target->id, $target->project_id)->first();
                if ($existing && ($existing->relation_type !== $canonical || $existing->issue_id !== $from && self::OPPOSITE[$canonical] !== $canonical)) {
                    ProjectAccess::reject(['issues'=>['Remove the existing relation before changing its type.']],400);
                }
                $now = now()->utc();
                if (!$existing) {
                    DB::table('issue_relations')->insert(['id'=>(string)Str::uuid(),'created_at'=>$now,'updated_at'=>$now,
                        'created_by_id'=>$access->actor,'updated_by_id'=>$access->actor,'project_id'=>$access->project->id,
                        'workspace_id'=>$access->project->workspace_id,'relation_type'=>$canonical,'issue_id'=>$from,'related_issue_id'=>$to]);
                    self::activity($access,$id,'relation','created',null,$kind,null,null);
                    self::activity($access,$target->id,'relation','created',null,self::OPPOSITE[$kind]??$inverse[$kind],null,null,$target->project_id);
                }
                $result[] = array_intersect_key(WorkItemRead::resource($target,false),array_flip(['id','project_id','name','sequence_id','state_id','priority'])) + [
                    'relation_type' => $canonical, 'created_by' => $existing?->created_by_id ?? $access->actor,
                    'updated_by' => $existing?->updated_by_id ?? $access->actor,
                    'created_at' => $existing ? \Carbon\CarbonImmutable::parse($existing->created_at)->utc()->toISOString() : $now->toISOString(),
                    'updated_at' => $existing ? \Carbon\CarbonImmutable::parse($existing->updated_at)->utc()->toISOString() : $now->toISOString(),
                ];
            }
            return response()->json($result,201);
        });
    }

    public function removeRelation(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $access = $this->writer($request);
            $id = $request->route('issue');
            $other = $request->input('related_issue');
            if (!is_string($other) || !Str::isUuid($other)) {
                ProjectAccess::reject(['related_issue'=>['Choose a related work item.']],400);
            }
            $target = ViewScope::projectWorkspace($access)->issues()->where('i.id',$other)->firstOrFail();
            $this->authorizeRelationTarget($request,$access,$target);
            $pair = $this->pair($access,$id,$other,$target->project_id);
            $entry = (clone $pair)->firstOrFail();
            $pair->where('id',$entry->id)->update(['deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$access->actor]);
            $inverse=self::OPPOSITE[$entry->relation_type]??$entry->relation_type;
            self::activity($access,$id,'relation','deleted',$entry->issue_id===$id?$entry->relation_type:$inverse,null,null,null);
            self::activity($access,$other,'relation','deleted',$entry->issue_id===$id?$inverse:$entry->relation_type,null,null,null,$target->project_id);
            return response()->noContent();
        });
    }

    private function writer(Request $request): ProjectAccess
    {
        $access = ProjectAccess::resolve($request,true);
        WorkItemRead::query($access)->where('i.id',$request->route('issue'))->firstOrFail(['i.id']);
        if ($access->project->role<15) {
            ProjectAccess::denied();
        }
        return $access;
    }

    private function authorizeRelationTarget(Request $request, ProjectAccess $access, object $target): void
    {
        if ($target->project_id !== $access->project->id && ProjectAccess::resolve($request,true,projectId:$target->project_id)->project->role<15) {
            ProjectAccess::denied();
        }
    }

    private function identifiers(Request $request, string $key): array
    {
        $validator = Validator::make($request->only($key), [$key=>['required','array','list','min:1','max:100'],
            $key.'.*'=>['required','uuid','distinct']]);
        if ($validator->fails()) {
            ProjectAccess::reject($validator->errors()->toArray(),400);
        }
        return $validator->validated()[$key];
    }

    private function pair(ProjectAccess $access, string $issue, string $related, string $targetProject): \Illuminate\Database\Query\Builder
    {
        return DB::table('issue_relations')->where('workspace_id',$access->project->workspace_id)->whereNull('deleted_at')
            ->whereIn('project_id',[$access->project->id,$targetProject])->where(fn($q)=>$q->where(fn($p)=>$p->where('issue_id',$issue)->where('related_issue_id',$related))
                ->orWhere(fn($p)=>$p->where('issue_id',$related)->where('related_issue_id',$issue)));
    }

    public static function activity(ProjectAccess $access, string $issue, string $field, string $verb, ?string $old, ?string $new, ?string $previous, ?string $next, ?string $project=null): void
    {
        $time=now()->utc();
        ActivityInbox::record(['id'=>(string)Str::uuid(),'created_at'=>$time,'updated_at'=>$time,'epoch'=>$time->timestamp,
            'actor_id'=>$access->actor,'workspace_id'=>$access->project->workspace_id,'project_id'=>$project??$access->project->id,
            'issue_id'=>$issue,'field'=>$field,'verb'=>$verb,'comment'=>$verb.' the '.$field,'old_value'=>$old,'new_value'=>$new,
            'old_identifier'=>$previous,'new_identifier'=>$next,'attachments'=>'{}']);
    }
}
