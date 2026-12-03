<?php

namespace App\Personal;

use App\Views\ViewFilters;
use App\WorkItems\ProjectCollection;
use App\WorkItems\WorkItemRead;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class ProfileIssues
{
    /** The base query already restricts every issue to the requesting member's current visibility. */
    public static function page(Request $request, WorkspaceData $scope, Builder $issues): JsonResponse
    {
        $filters = $request->only(['priority', 'state_group', 'labels', 'start_date', 'target_date']);
        foreach ($filters as $field => $value) {
            abort_unless(is_string($value), 400);
            if (in_array($field, ['priority', 'state_group', 'labels'], true)) {
                $filters[$field] = explode(',', $value);
            }
        }
        ViewFilters::apply($filters, $issues);
        if ($request->query('sub_issue') === 'false') {
            $issues->whereNull('i.parent_id');
        }
        $order = match ($request->query('order_by', '-created_at')) {
            'sort_order' => 'i.sort_order asc', '-created_at' => 'i.created_at desc', '-updated_at' => 'i.updated_at desc',
            'start_date' => 'i.start_date asc', 'target_date' => 'i.target_date asc nulls last', '-priority' => "CASE i.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 WHEN 'low' THEN 4 ELSE 5 END",
            default => abort(400, 'Invalid profile issue ordering'),
        };
        $order .= ', i.id';
        if (!$group = $request->query('group_by')) {
            return ProjectCollection::page($request, $issues->orderByRaw($order), fn ($row) => WorkItemRead::resource($row, false));
        }
        $column = match ($group) {
            'priority' => 'i.priority', 'state__group' => 's."group"', 'project_id' => 'i.project_id',
            'labels__id' => 'profile_labels.label_id', default => abort(400, 'Invalid profile issue grouping'),
        };
        [$size, $page] = ProjectCollection::window($request);
        $total = (clone $issues)->count();
        if ($group === 'labels__id') {
            $labels = DB::table('issue_labels as il')->join('labels as l', fn ($join) => $join->on('l.id','=','il.label_id')
                ->on('l.project_id','=','il.project_id')->on('l.workspace_id','=','il.workspace_id'))
                ->where('il.workspace_id', $scope->workspace->id)->whereNull('il.deleted_at')->whereNull('l.deleted_at')
                ->select('il.issue_id', 'il.project_id', 'il.label_id')->distinct();
            $issues->leftJoinSub($labels, 'profile_labels', fn ($join) => $join->on('profile_labels.issue_id','=','i.id')->on('profile_labels.project_id','=','i.project_id'));
        }
        $counts = (clone $issues)->select([])->selectRaw($column.' as group_key, count(*) as group_count')->groupByRaw($column)->get();
        $groups = [];
        if ($total) {
            $initial = match ($group) {
                'priority' => ['urgent','high','medium','low','none'],
                'state__group' => ['backlog','unstarted','started','completed','cancelled'],
                'project_id' => $scope->projects()->pluck('p.id'), 'labels__id' => [],
            };
            foreach ($initial as $key) {
                $groups[$key] = ['results'=>[], 'total_results'=>0];
            }
        }
        foreach ($counts as $entry) {
            $groups[$entry->group_key ?? 'None'] = ['results'=>[], 'total_results'=>(int) $entry->group_count];
        }
        $ranked = $issues->selectRaw($column.' as group_key, row_number() over (partition by '.$column.' order by '.$order.') as group_rank');
        $rows = DB::query()->fromSub($ranked, 'ranked')->whereBetween('group_rank', [$page * $size + 1, ($page + 1) * $size])
            ->orderBy('group_rank')->get();
        foreach ($rows as $row) {
            $key = $row->group_key ?? 'None';
            unset($row->group_key, $row->group_rank);
            $groups[$key]['results'][] = WorkItemRead::resource($row, false);
        }
        $max = (int) ($counts->max('group_count') ?? 0);
        return response()->json(['results'=>(object) $groups, 'count'=>$rows->count(), 'total_count'=>$total, 'total_results'=>$total,
            'grouped_by'=>$group, 'sub_grouped_by'=>null, 'extra_stats'=>null, 'total_pages'=>(int) ceil($max / $size),
            'prev_cursor'=>$size.':'.($page - 1).':1', 'next_cursor'=>$size.':'.($page + 1).':0',
            'prev_page_results'=>$page > 0, 'next_page_results'=>($page + 1) * $size < $max]);
    }
}
