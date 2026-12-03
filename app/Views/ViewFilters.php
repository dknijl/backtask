<?php

namespace App\Views;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class ViewFilters
{
    private const COLUMNS = [
        'priority' => ['priority', 'i.priority'], 'state' => ['state', 'i.state_id'],
        'state_group' => ['state__group', 's.group'], 'project' => ['project', 'i.project_id'],
        'created_by' => ['created_by', 'i.created_by_id'], 'parent' => ['parent', 'i.parent_id'],
        'estimate_point' => ['estimate_point', 'i.estimate_point_id'],
    ];
    private const RELATIONS = [
        'mention' => ['issue_mention__mention_id', 'issue_mentions', 'mention_id', 'issue_mention'],
        'labels' => ['labels', 'issue_labels', 'label_id', 'label_issue'],
        'assignees' => ['assignees', 'issue_assignees', 'assignee_id', 'issue_assignee'],
        'module' => ['issue_module__module_id', 'module_issues', 'module_id', 'issue_module'],
        'cycle' => ['issue_cycle__cycle_id', 'cycle_issues', 'cycle_id', 'issue_cycle'],
        'subscriber' => ['issue_subscribers__subscriber_id', 'issue_subscribers', 'subscriber_id', 'issue_subscribers'],
    ];

    /** Match the rich filter structure emitted by the reference migration for supported legacy fields. */
    public static function expression(array $filters): array
    {
        $fields = ['priority' => 'priority', 'state' => 'state_id', 'state_group' => 'state_group', 'project' => 'project_id',
            'created_by' => 'created_by_id', 'labels' => 'label_id', 'assignees' => 'assignee_id', 'subscriber' => 'subscriber_id',
            'cycle' => 'cycle_id', 'module' => 'module_id', 'mention' => 'mention_id'];
        $conditions = [];
        foreach ($filters as $key => $value) {
            if (!$value || $value === 'null') continue;
            if (isset($fields[$key])) {
                $conditions[] = [$fields[$key].'__in' => $value];
            } elseif (in_array($key, ['start_date', 'target_date'], true)) {
                $conditions[] = [$key.'__exact' => $value];
            } else {
                // Some older filters have no rich representation. Keep the entire legacy expression authoritative.
                return [];
            }
        }
        return count($conditions) > 1 ? ['and' => $conditions] : ($conditions[0] ?? []);
    }

    /** Validate write input and translate the selected filters into the adopted Django query representation. */
    public static function apply(array $filters, ?Builder $items = null, ?ViewScope $scope = null): array
    {
        $query = [];
        foreach ($filters as $key => $values) {
            if ($values === [] || $values === null || $values === '' || $values === 'null') {
                continue;
            }
            if ($key === 'notified') {
                abort_unless($scope && \App\Backtask\WorkspaceMode::enabled($scope->workspace) && in_array($values,[true,'true'],true),400);
                $items?->whereExists(fn($notes)=>$notes->from('notifications as n')->selectRaw('1')->whereColumn('n.entity_identifier','i.id')
                    ->whereColumn('n.workspace_id','i.workspace_id')->whereColumn('n.project_id','i.project_id')
                    ->where('n.entity_name','issue')->where('n.receiver_id',$scope->actor)->whereNull('n.deleted_at'));
                continue;
            }
            if ($key === 'name') {
                abort_unless(is_string($values) && mb_strlen($values) <= 255, 400, 'Invalid name filter');
                $items?->whereLike('i.name', '%'.addcslashes($values, '\\%_').'%');
                $query['name__icontains'] = $values;
                continue;
            }
            if (in_array($key, ['start_date', 'target_date'], true)) {
                abort_unless(is_string($values) && !Validator::make(['date' => $values], ['date' => 'date_format:Y-m-d'])->fails(), 400, 'Invalid date filter');
                $query[$key] = $values;
                $items?->where('i.'.$key, $values);
                continue;
            }
            $column = self::COLUMNS[$key] ?? null;
            $relation = self::RELATIONS[$key] ?? null;
            abort_unless($column || $relation, 400, 'Unsupported saved view filter');
            $rule = match ($key) {
                'priority' => Rule::in(['none', 'low', 'medium', 'high', 'urgent']),
                'state_group' => Rule::in(['backlog', 'unstarted', 'started', 'completed', 'cancelled', 'triage']),
                default => 'uuid',
            };
            abort_if(Validator::make(['values' => $values], ['values' => 'required|array|list|max:1000', 'values.*' => ['required', $rule]])->fails(), 400, 'Invalid '.$key.' filter');
            if ($column) {
                $items?->whereIn($column[1], $values);
                $query[$column[0].'__in'] = $values;
            } else {
                [$lookup, $table, $field, $reverse] = $relation;
                $query[$lookup.'__in'] = $values;
                $query[$reverse.'__deleted_at__isnull'] = true;
                $items?->whereExists(function (Builder $related) use ($table, $field, $values): void {
                    $related->selectRaw('1')->from($table.' as r')->whereColumn('r.issue_id', 'i.id')
                        ->whereColumn('r.project_id', 'i.project_id')->whereColumn('r.workspace_id', 'i.workspace_id')
                        ->whereNull('r.deleted_at')->whereIn('r.'.$field, $values);
                });
            }
        }
        return $query;
    }
}
