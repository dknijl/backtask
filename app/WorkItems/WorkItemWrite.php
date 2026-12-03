<?php

namespace App\WorkItems;

use App\Personal\ActivityInbox;

use App\Webhooks\DomainWebhooks;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class WorkItemWrite
{
    public function save(Request $request, ?string $intakeState = null, ?Closure $beforeSnapshot = null, ?string $intakeIssueId = null): object
    {
        return DB::transaction(function () use ($request, $intakeState, $beforeSnapshot, $intakeIssueId): object {
            $access = ProjectAccess::resolve($request, true);
            $id = $intakeIssueId ?? $request->route('issue');
            $current = $intakeIssueId ? DB::table('issues')->where('workspace_id', $access->project->workspace_id)
                ->where('project_id', $access->project->id)->where('id', $intakeIssueId)->whereNull('deleted_at')->lockForUpdate()->firstOrFail()
                : ($id ? WorkItemRead::one($access, 'id', $id) : null);
            if ($intakeIssueId && $current->created_by_id === $access->actor) {
                // Intake creators may correct their own submission, including restricted guests.
                abort_unless(DB::table('intake_issues')->where('issue_id', $id)->where('project_id', $access->project->id)
                    ->where('workspace_id', $access->project->workspace_id)->whereNull('deleted_at')->exists(), 404);
            } elseif ($intakeState === null) {
                $access->mayWrite($current);
            }
            \App\Backtask\IssueAttributes::defaults($access,$request,!$current);
            $data = $this->fields($request, $current);
            $attachments=$data['attachment_ids']??[];
            $notify=$data['notify_ids']??[];
            unset($data['attachment_ids'],$data['notify_ids']);
            $attributeLinks=\App\Backtask\IssueAttributes::extract($data);
            $custom=$data['custom_fields']??[];
            unset($data['custom_fields']);
            $backtask=\App\Backtask\WorkspaceMode::enabled($access->project->workspace_id);
            abort_if(!$backtask && $request->has('custom_fields'),404);
            if (array_key_exists('parent', $data)) {
                if (array_key_exists('parent_id', $data) && $data['parent'] !== $data['parent_id']) {
                    ProjectAccess::reject(['parent' => ['Conflicting parent values.']], 400);
                }
                $data['parent_id'] = $data['parent'];
                unset($data['parent']);
            }
            if (array_key_exists('parent_id', $data)) {
                IssueParent::validate($access, $data['parent_id'], $id ? [$id] : []);
            }
            if (array_key_exists('description_html', $data)) {
                $description = app(WorkItemDescription::class);
                if ($current && !$description->canEdit($current)) {
                    ProjectAccess::reject(['description_html' => ['This description requires the rich-text editor.']], 409);
                }
                $data['description_html'] = $description->html($data['description_html'] ?? '') ?: '<p></p>';
                $data['description_stripped'] = trim(html_entity_decode(strip_tags($data['description_html']), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
            $stateKey = $access->external ? 'state' : 'state_id';
            $assigneeKey = $access->external ? 'assignees' : 'assignee_ids';
            $assignees = $data[$assigneeKey] ?? null;
            $labelKey = $access->external ? 'labels' : 'label_ids';
            $labels = $data[$labelKey] ?? null;
            unset($data[$assigneeKey], $data[$labelKey]);
            $project = $access->project;
            $actor = $access->actor;
            $state = null;
            if (!$current || array_key_exists($stateKey, $data)) {
                $states = DB::table('states')->where('project_id', $project->id)->where('workspace_id', $project->workspace_id)
                    ->whereNull('deleted_at')->when($intakeState !== null, fn ($q) => $q->where('id', $intakeState)->where('group', 'triage'),
                        fn ($q) => $q->where('is_triage', false)->where('group', '!=', 'triage'));
                $state = isset($data[$stateKey]) ? $states->where('id', $data[$stateKey])->first()
                    : $states->orderByDesc('default')->orderBy('sequence')->orderBy('created_at')->first();
                if (!$state) {
                    ProjectAccess::reject([$stateKey => ['State is not valid for this project.']], 400);
                }
                unset($data[$stateKey]);
                $data['state_id'] = $state->id;
                if (!$current || $current->state_id !== $state->id) {
                    $data['completed_at'] = $state->group === 'completed' ? now() : null;
                }
            }
            $now = now();
            $stamp = ['workspace_id' => $project->workspace_id, 'project_id' => $project->id, 'created_at' => $now, 'updated_at' => $now];
            $webhookChanges = [];
            if (!$current) {
                [$id, $type] = IssueCreation::insert($stamp, $actor, $data);
                CreationAttachments::bind($access,$id,$attachments);
                $this->activity($stamp, $id, $actor, ['verb' => 'created', 'comment' => 'created the issue'], array_values(array_diff($notify,$assignees??[])));
            } else {
                CreationAttachments::bind($access, $id, $attachments);
                DB::table('issues')->where('id', $id)->update($data + ['updated_by_id' => $actor, 'updated_at' => $now->format('Y-m-d H:i:s.u')]);
                foreach (['name', 'priority', 'state_id', 'start_date', 'target_date', 'description_html', 'parent_id', 'type_id'] as $column) {
                    if (!array_key_exists($column, $data) || $current->$column === $data[$column]) {
                        continue;
                    }
                    $field = match ($column) { 'state_id' => 'state', 'parent_id' => 'parent', default => $column };
                    $webhookChanges[$field] = [$current->$column, $data[$column]];
                    $change = ['field' => $field, 'verb' => 'updated', 'comment' => 'updated the '.str_replace('_', ' ', $field).' to',
                        'old_value' => $current->$column, 'new_value' => $data[$column]];
                    if ($column === 'state_id') {
                        $change['old_identifier'] = $current->state_id;
                        $change['new_identifier'] = $state->id;
                        $change['old_value'] = DB::table('states')->where('id', $current->state_id)->value('name');
                        $change['new_value'] = $state->name;
                    }
                    if ($column === 'parent_id') {
                        $change['old_identifier'] = $current->parent_id;
                        $change['new_identifier'] = $data['parent_id'];
                    }
                    $this->activity($stamp, $id, $actor, $change);
                }
            }
            if ($assignees !== null) {
                $changed = $this->assign($stamp, $id, $actor, $assignees, $assigneeKey);
                if ($changed !== null) {
                    $webhookChanges['assignees'] = $changed;
                }
            }
            if ($labels !== null) {
                $eligible = DB::table('labels')->where('workspace_id', $project->workspace_id)->where('project_id', $project->id)
                    ->whereNull('deleted_at')->whereIn('id', $labels)->pluck('name', 'id')->all();
                if (count($eligible) !== count($labels)) {
                    ProjectAccess::reject([$labelKey => ['Choose labels from this project.']], 400);
                }
                $change = $this->setLinks($stamp, $id, $actor, 'label', $labels, $eligible);
                if ($change !== null) {
                    $webhookChanges['labels'] = $change;
                }
            }
            if ($backtask && (!$current || $custom || isset($data['type_id']))) {
                $effectiveType=$data['type_id']??$current?->type_id??$type??null;
                \App\Backtask\CustomFields::assign($access,'issue',$id,$effectiveType,$custom,!$current || isset($data['type_id']));
            }
            if ($attributeLinks) {
                $webhookChanges+=\App\Backtask\IssueAttributes::assign($access,$id,$attributeLinks);
            }
            if ($beforeSnapshot) {
                $beforeSnapshot($id, $access);
            }
            if (!$current || $webhookChanges) {
                IssueSnapshots::record($access, $id);
            }
            DomainWebhooks::record($access, 'issue', $id, $current ? 'updated' : 'created', $webhookChanges);
            if (!$current || (isset($data['description_html']) && $current->description_html !== $data['description_html'])) {
                IssueVersions::record($id, $actor);
            }
            return $intakeState === null && !$intakeIssueId ? WorkItemRead::one($access, 'id', $id)
                : DB::table('issues')->where('workspace_id', $project->workspace_id)->where('project_id', $project->id)->where('id', $id)->firstOrFail();
        });
    }

    private function fields(Request $request, ?object $current): array
    {
        $stateKey = $request->routeIs('external.*') ? 'state' : 'state_id';
        $input = $request->except(['csrfmiddlewaretoken', '_token', 'id', 'project', 'workspace', 'created_by',
            'updated_by', 'created_at', 'updated_at', 'sequence_id', 'deleted_at', 'archived_at', 'completed_at']);
        $rules = ['custom_fields'=>['sometimes','array','max:150'],'custom_fields.*'=>['nullable'],'name' => [$current ? 'sometimes' : 'required', 'required', 'string', 'max:255'],
            'parent' => ['sometimes', 'nullable', 'uuid'], 'parent_id' => ['sometimes', 'nullable', 'uuid'],
            'description_html' => ['sometimes', 'nullable', 'string', 'max:1048576'], $stateKey => ['nullable', 'uuid'], 'priority' => ['in:urgent,high,medium,low,none'],
            'start_date' => ['nullable', 'date_format:Y-m-d'], 'target_date' => ['nullable', 'date_format:Y-m-d']];
        if (!$request->routeIs('external.*')) $rules['type_id']=['sometimes','uuid'];
        foreach ($request->routeIs('external.*') ? ['assignees', 'labels'] : ['assignee_ids', 'label_ids','category_ids','version_ids','milestone_ids'] as $key) {
            $rules[$key] = ['sometimes', 'array', 'list'];
            $rules[$key.'.*'] = ['required', 'uuid', 'distinct'];
        }
        if ((!$current && !$request->routeIs('external.*')) || $request->routeIs('member.issues.update')) {
            foreach($current ? ['attachment_ids'] : ['attachment_ids','notify_ids'] as $field){$rules[$field]='sometimes|array|list|max:100';$rules[$field.'.*']='required|uuid|distinct';}
        }
        if ($current && !$request->routeIs('external.*') && array_key_exists('base_updated_at',$input)) {
            $version=\Carbon\CarbonImmutable::parse($current->updated_at)->utc()->format('Y-m-d\TH:i:s.u\Z');
            if ($input['base_updated_at']!==$version) ProjectAccess::reject(['error'=>'version_conflict'],409);
            unset($input['base_updated_at']);
        }
        $validator = Validator::make($input, $rules);
        if ($validator->fails()) {
            ProjectAccess::reject($validator->errors()->toArray(), 400);
        }
        if ($unsupported = array_diff_key($input, $rules)) {
            ProjectAccess::reject(['error' => 'Unsupported work item fields.', 'fields' => array_keys($unsupported)], 400);
        }
        $start = array_key_exists('start_date', $input) ? $input['start_date'] : $current?->start_date;
        $target = array_key_exists('target_date', $input) ? $input['target_date'] : $current?->target_date;
        if ($start && $target && $start > $target) {
            ProjectAccess::reject(['non_field_errors' => ['Start date cannot exceed target date']], 400);
        }
        return $validator->validated();
    }

    private function assign(array $stamp, string $issue, string $actor, array $ids, string $field): ?array
    {
        $members = DB::table('project_members as pm')->join('workspace_members as wm', function ($join) {
            $join->on('wm.workspace_id', '=', 'pm.workspace_id')->on('wm.member_id', '=', 'pm.member_id');
        })->join('users as u', 'u.id', '=', 'pm.member_id')->where('pm.workspace_id', $stamp['workspace_id'])
            ->where('pm.project_id', $stamp['project_id'])->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')
            ->whereIn('pm.role', [15, 20])->whereIn('wm.role', [15, 20])->where('pm.is_active', true)
            ->where('wm.is_active', true)->where('u.is_active', true)->where('u.is_bot', false)
            ->whereIn('u.id', $ids)->pluck('u.display_name', 'u.id');
        if ($members->count() !== count($ids)) {
            ProjectAccess::reject([$field => ['Assignees must be active members of this project.']], 400);
        }
        return $this->setLinks($stamp, $issue, $actor, 'assignee', $ids, $members->all());
    }

    private function setLinks(array $stamp, string $issue, string $actor, string $entity, array $ids, array $eligible): ?array
    {
        $table = 'issue_'.$entity.'s';
        $column = $entity.'_id';
        $links = DB::table($table)->where('workspace_id', $stamp['workspace_id'])->where('project_id', $stamp['project_id'])
            ->where('issue_id', $issue)->whereNull('deleted_at');
        $previous = $links->pluck($column)->all();
        $removed = array_diff($previous, $ids);
        $added = array_diff($ids, $previous);
        if (!$removed && !$added) {
            return null;
        }
        if ($removed) {
            (clone $links)->whereIn($column, $removed)->update(['deleted_at' => now()->format('Y-m-d H:i:s.uP'),
                'updated_at' => $stamp['updated_at'], 'updated_by_id' => $actor]);
            $names = $entity === 'assignee' ? DB::table('users')->whereIn('id', $removed)->pluck('display_name', 'id')
                : DB::table('labels')->where('workspace_id', $stamp['workspace_id'])->where('project_id', $stamp['project_id'])
                    ->whereIn('id', $removed)->pluck('name', 'id');
            foreach ($removed as $removedId) {
                $this->activity($stamp, $issue, $actor, ['verb' => 'updated', 'field' => $entity.'s', 'comment' => 'removed the '.$entity,
                    'old_identifier' => $removedId, 'old_value' => $names->get($removedId)]);
            }
        }
        foreach ($added as $addedId) {
            DB::table($table)->insert($stamp + ['id' => (string) Str::uuid(), 'issue_id' => $issue,
                $column => $addedId, 'created_by_id' => $actor, 'updated_by_id' => $actor]);
            $this->activity($stamp, $issue, $actor, ['verb' => 'updated', 'field' => $entity.'s', 'comment' => 'added the '.$entity,
                'new_identifier' => $addedId, 'new_value' => $eligible[$addedId]]);
        }
        return [$previous, $ids];
    }

    private function activity(array $stamp, string $issue, string $actor, array $change,array $notify=[]): void
    {
        ActivityInbox::record($stamp + $change + ['id' => (string) Str::uuid(), 'issue_id' => $issue,
            'actor_id' => $actor, 'epoch' => now()->timestamp, 'attachments' => '{}'],$notify);
    }
}
