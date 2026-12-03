<?php

namespace App\WorkItems;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class WorkItemRead
{
    public static function query(ProjectAccess $access, ?bool $archived = false, bool $includeTriage = false): Builder
    {
        $ownOnly = $access->project->role === 5 && !$access->project->guest_view_all_features;
        $visible = $ownOnly ? fn (Builder $query, string $alias) => $query->where($alias.'.created_by_id', $access->actor) : null;
        $query = self::inWorkspace($access->project->workspace_id, $archived, relatedVisibility: $visible, includeTriage: $includeTriage)->where('i.project_id', $access->project->id);
        if (!$access->external && \App\Backtask\WorkspaceMode::enabled($access->project->workspace_id)) {
            \App\Backtask\IssueAttributes::project($query,$access);
        }
        return $ownOnly ? $visible($query, 'i') : $query;
    }

    public static function inProject(string $workspace, string $project, bool $archived = false): Builder
    {
        return self::inWorkspace($workspace, $archived)->where('i.project_id', $project);
    }

    public static function inWorkspace(string $workspace, ?bool $archived = false, ?Closure $relatedVisibility = null, bool $includeTriage = false): Builder
    {
        $query = DB::table('issues as i')->leftJoin('states as s', function ($join): void {
            $join->on('s.id', '=', 'i.state_id')->on('s.workspace_id', '=', 'i.workspace_id')->on('s.project_id', '=', 'i.project_id');
        })
            ->where('i.workspace_id', $workspace)
            ->whereNull('i.deleted_at')->when($archived !== null, fn ($q) => $q->whereNull('i.archived_at', not: $archived))->where('i.is_draft', false)
            ->when(!$includeTriage, fn ($q) => $q->whereRaw('s."group" IS DISTINCT FROM ?', ['triage']))->select('i.*', 's.group as state_group');
        // Correlated aggregates keep pagination at one row per issue.
        foreach (['labels' => ['issue_labels', 'label_id'], 'assignees' => ['issue_assignees', 'assignee_id'],
            'module_ids' => ['module_issues', 'module_id']] as $alias => [$table, $column]) {
            $related = DB::table($table)->whereColumn('issue_id', 'i.id')->whereColumn('workspace_id', 'i.workspace_id')
                ->whereColumn('project_id', 'i.project_id')->whereNull('deleted_at');
            if ($table === 'issue_labels') {
                $related->whereExists(fn ($labels) => $labels->selectRaw('1')->from('labels')
                    ->whereColumn('labels.id', 'issue_labels.label_id')->whereColumn('labels.project_id', 'i.project_id')
                    ->whereColumn('labels.workspace_id', 'i.workspace_id')->whereNull('labels.deleted_at'));
            }
            if (DB::connection()->getDriverName() === 'sqlite') {
                $related->select($column)->orderByDesc('created_at')->orderBy('id');
                $aggregate = DB::query()->fromSub($related, 'ordered')->selectRaw("json_group_array($column)");
            } else {
                $aggregate = $related->selectRaw("json_agg($column ORDER BY created_at DESC, id)");
            }
            $query->selectSub($aggregate, $alias);
        }
        $query->selectSub(DB::table('cycle_issues')->whereColumn('issue_id', 'i.id')->whereNull('deleted_at')
            ->whereColumn('workspace_id', 'i.workspace_id')->whereColumn('project_id', 'i.project_id')
            ->orderByDesc('created_at')->limit(1)->select('cycle_id'), 'cycle_id');
        $parent = DB::table('issues as parent')->whereColumn('parent.id', 'i.parent_id')->whereColumn('parent.workspace_id', 'i.workspace_id')
            ->whereColumn('parent.project_id', 'i.project_id')->whereNull('parent.deleted_at')->whereNull('parent.archived_at')->where('parent.is_draft', false)
            ->whereNotIn('parent.state_id', DB::table('states')->where('group', 'triage')->select('id'));
        if ($relatedVisibility) {
            $relatedVisibility($parent, 'parent');
        }
        $query->selectSub($parent->select('parent.id'), 'visible_parent_id');
        foreach (['attachment_count' => ['file_assets', 'issue_id'], 'link_count' => ['issue_links', 'issue_id'],
            'sub_issues_count' => ['issues', 'parent_id']] as $alias => [$table, $column]) {
            $related = DB::table($table)->whereColumn("$table.$column", 'i.id')->whereColumn("$table.workspace_id", 'i.workspace_id')->whereNull("$table.deleted_at");
            if ($table === 'file_assets') {
                $related->where('entity_type', 'ISSUE_ATTACHMENT')->where(fn ($project) =>
                    $project->whereNull('file_assets.project_id')->orWhereColumn('file_assets.project_id', 'i.project_id'));
            } else {
                $related->whereColumn("$table.project_id", 'i.project_id');
            }
            if ($table === 'issues') {
                $related->whereNull('archived_at')->where('is_draft', false)->whereNotIn('state_id',
                    DB::table('states')->where('group', 'triage')->select('id'));
                if ($relatedVisibility) {
                    $relatedVisibility($related, 'issues');
                }
            }
            $query->selectSub($related->selectRaw('count(*)'), $alias);
        }
        return $query;
    }

    /** The issue conversation, files and reactions also belong to the active intake queue. */
    public static function conversationItems(string $workspace, bool $includeArchived = false): Builder
    {
        return DB::table('issues as i')->leftJoin('states as s', function ($join) {
            $join->on('s.id', '=', 'i.state_id')->on('s.project_id', '=', 'i.project_id')->on('s.workspace_id', '=', 'i.workspace_id');
        })->where('i.workspace_id', $workspace)->whereNull('i.deleted_at')->where('i.is_draft', false)
            ->when(!$includeArchived, fn ($q) => $q->whereNull('i.archived_at'))
            ->where(fn ($q) => $q->whereRaw('s."group" IS DISTINCT FROM ?', ['triage'])->orWhereExists(function ($intake) {
                $intake->selectRaw('1')->from('intake_issues as n')->join('intakes as t', 't.id', '=', 'n.intake_id')
                    ->join('projects as p', 'p.id', '=', 'n.project_id')->whereColumn('n.issue_id', 'i.id')
                    ->whereColumn('n.workspace_id', 'i.workspace_id')->whereColumn('n.project_id', 'i.project_id')
                    ->whereColumn('t.workspace_id', 'i.workspace_id')->whereColumn('t.project_id', 'i.project_id')
                    ->whereNull('n.deleted_at')->whereNull('t.deleted_at')->where('p.intake_view', true);
            }));
    }

    public static function conversationIssue(ProjectAccess $access, string $id, bool $includeArchived = false): object
    {
        return self::conversationItems($access->project->workspace_id, $includeArchived)->where('i.project_id', $access->project->id)
            ->where('i.id', $id)->when($access->project->role === 5 && !$access->project->guest_view_all_features,
                fn ($q) => $q->where('i.created_by_id', $access->actor))->firstOrFail(['i.id','i.name','i.sequence_id']);
    }

    public static function one(ProjectAccess $access, string $column, string|int $value): object
    {
        return self::query($access)->where('i.'.$column, $value)->first()
            ?? ProjectAccess::reject(['error' => 'The requested resource does not exist.'], 404);
    }

    public static function resource(object $row, bool $external): array
    {
        $data = (array) $row;
        $data['parent_id'] = $data['visible_parent_id'];
        unset($data['visible_parent_id']);
        foreach (['labels', 'assignees', 'module_ids'] as $key) {
            $data[$key] = json_decode($data[$key] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        }
        if (array_key_exists('custom_fields',$data)) $data['custom_fields']=(object)json_decode($data['custom_fields']??'{}',true,flags:JSON_THROW_ON_ERROR);
        foreach (['category_ids','version_ids','milestone_ids'] as $key) {
            if (array_key_exists($key,$data)) $data[$key]=json_decode($data[$key]??'[]',true,flags:JSON_THROW_ON_ERROR);
        }
        foreach (['created_at', 'updated_at', 'completed_at'] as $key) {
            if ($data[$key] !== null) {
                $data[$key] = CarbonImmutable::parse($data[$key])->utc()->format('Y-m-d\TH:i:s.u\Z');
            }
        }
        if (is_resource($data['description_binary'])) {
            $data['description_binary'] = base64_encode(stream_get_contents($data['description_binary']));
        } elseif (is_string($data['description_binary'])) {
            $data['description_binary'] = base64_encode($data['description_binary']);
        }
        $data['is_draft'] = (bool) $data['is_draft'];
        unset($data['state_group'], $data['description_json'], $data['description_stripped']);
        foreach (['created_by', 'updated_by', 'estimate_point'] as $key) {
            $data[$key] = $data[$key.'_id'];
            unset($data[$key.'_id']);
        }
        if ($external) {
            foreach (['parent', 'workspace', 'project', 'state'] as $key) {
                $data[$key] = $data[$key.'_id'];
                unset($data[$key.'_id']);
            }
            $data['type'] = $data['type_id'];
            unset($data['attachment_count'], $data['link_count'], $data['sub_issues_count'], $data['cycle_id'], $data['module_ids']);
        } else {
            $data['label_ids'] = $data['labels'];
            $data['assignee_ids'] = $data['assignees'];
        }
        return $data;
    }
}
