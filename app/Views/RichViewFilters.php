<?php

namespace App\Views;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Validator;

final class RichViewFilters
{
    private const FIELDS = ['priority' => 'priority', 'state_group' => 'state_group', 'state_id' => 'state',
        'project_id' => 'project', 'assignee_id' => 'assignees', 'cycle_id' => 'cycle', 'module_id' => 'module',
        'label_id' => 'labels', 'created_by_id' => 'created_by', 'mention_id' => 'mention', 'subscriber_id' => 'subscriber'];

    /** Nest the expression under the already permission-scoped query. */
    public static function apply(array $node, Builder $query, string $timezone, int $depth = 0): void
    {
        abort_if(!$node || array_is_list($node) || $depth > 12, 400, 'Invalid view filter expression.');
        foreach ($node as $field => $value) {
            if (in_array($field, ['and', 'or', 'not'], true)) {
                abort_unless(count($node) === 1 && is_array($value), 400);
                if ($field === 'not') {
                    $query->whereNot(fn ($nested) => self::apply($value, $nested, $timezone, $depth + 1));
                } else {
                    abort_unless(array_is_list($value) && count($value) >= 1 && count($value) <= 100, 400);
                    $query->where(function ($group) use ($value, $field, $timezone, $depth) {
                        foreach ($value as $child) {
                            abort_unless(is_array($child), 400);
                            $group->where(fn ($nested) => self::apply($child, $nested, $timezone, $depth + 1), boolean: $field);
                        }
                    });
                }
                return;
            }
            [$key, $lookup] = array_pad(explode('__', $field, 2), 2, 'exact');
            if (in_array($key, ['start_date', 'target_date', 'created_at', 'updated_at'], true)) {
                $values = $lookup === 'range' && is_string($value) ? explode(',', $value) : (is_array($value) ? $value : [$value]);
                abort_unless(in_array($lookup, ['range', 'exact'], true) && count($values) === ($lookup === 'range' ? 2 : 1)
                    && !Validator::make(['dates' => $values], ['dates' => 'array|list', 'dates.*' => 'required|date_format:Y-m-d'])->fails(), 400);
                if (in_array($key, ['created_at', 'updated_at'], true)) {
                    $first = CarbonImmutable::parse($values[0], $timezone)->startOfDay()->utc();
                    $after = CarbonImmutable::parse(end($values), $timezone)->startOfDay()->addDay()->utc();
                    $query->where('i.'.$key, '>=', $first)->where('i.'.$key, '<', $after);
                    continue;
                }
                $query->whereDate('i.'.$key, $lookup === 'range' ? '>=' : '=', $values[0]);
                if ($lookup === 'range') $query->whereDate('i.'.$key, '<=', $values[1]);
                continue;
            }
            if (in_array($key, ['is_archived', 'is_draft'], true)) {
                $flag = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                abort_unless($lookup === 'exact' && $flag !== null && $value !== null, 400);
                if ($key === 'is_archived') $query->whereNull('i.archived_at', not: $flag);
                else $query->where('i.is_draft', $flag);
                continue;
            }
            abort_unless(isset(self::FIELDS[$key]) && in_array($lookup, ['exact', 'in'], true), 400, 'Unsupported view condition.');
            $values = $lookup === 'in' ? (is_string($value) ? explode(',', $value) : $value) : [$value];
            abort_unless(is_array($values) && count($values) > 0, 400);
            ViewFilters::apply([self::FIELDS[$key] => $values], $query);
        }
    }
}
