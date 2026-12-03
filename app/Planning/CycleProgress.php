<?php

namespace App\Planning;

use App\WorkItems\WorkItemRead;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CycleProgress
{
    private const GROUPS = ['backlog', 'unstarted', 'started', 'completed', 'cancelled'];

    public function show(Request $request): JsonResponse
    {
        $group = PlanningGroup::resolve($request, allowGuest: true);
        $cycle = $group->find($request->route('group'));
        $snapshot = json_decode($cycle->progress_snapshot, true, flags: JSON_THROW_ON_ERROR);
        // A restricted guest can only inspect aggregates based on work items currently visible to them.
        $mayReadSnapshot = $group->access->project->role > 5 || $group->access->project->guest_view_all_features;
        if ($request->is('*/analytics')) {
            if (!$cycle->start_date || !$cycle->end_date) {
                return response()->json(['error' => 'Cycle has no start or end date'], 400);
            }
            if ($snapshot && $mayReadSnapshot) {
                return response()->json($snapshot['distribution']);
            }
            $type = $request->query('type', 'issues');
            if ($type !== 'issues' && ($type !== 'points' || !$this->usesPoints($group))) {
                return response()->json(['labels' => [], 'assignees' => [], 'completion_chart' => (object) []]);
            }
            return response()->json($this->distribution($group, $cycle, $type === 'points'));
        }
        $stats = $this->totals($group, $cycle);
        if ($mayReadSnapshot && $snapshot) {
            foreach (['total', ...self::GROUPS] as $field) {
                $stats[$field.'_issues'] = $snapshot[$field.'_issues'] ?? 0;
            }
        }
        return response()->json($stats);
    }

    public function snapshot(PlanningGroup $group, object $cycle): array
    {
        $counts = array_intersect_key($this->totals($group, $cycle), array_flip(array_map(fn ($name) => $name.'_issues', ['total', ...self::GROUPS])));
        return $counts + ['distribution' => $this->distribution($group, $cycle, false),
            'estimate_distribution' => $this->usesPoints($group) ? $this->distribution($group, $cycle, true) : (object) []];
    }

    private function items(PlanningGroup $group, object $cycle): Builder
    {
        $ids = $group->rows('cycle_issues')->where('cycle_id', $cycle->id)->select('issue_id');
        return WorkItemRead::query($group->access)->whereIn('i.id', $ids)->select([])
            ->leftJoin('estimate_points as p', 'p.id', '=', 'i.estimate_point_id')->leftJoin('estimates as e', 'e.id', '=', 'p.estimate_id');
    }

    private function usesPoints(PlanningGroup $group): bool
    {
        return DB::table('projects as p')->join('estimates as e', 'e.id', '=', 'p.estimate_id')->where('p.id', $group->access->project->id)
            ->where('p.workspace_id', $group->access->project->workspace_id)->where('e.type', 'points')->exists();
    }

    private function totals(PlanningGroup $group, object $cycle): array
    {
        $q = $this->items($group, $cycle)->selectRaw('count(*) as total_issues')
            ->selectRaw("sum(".PlanningGroup::estimateValue('p').") filter (where e.type = 'points') as total_estimate_points");
        foreach (self::GROUPS as $state) {
            $q->selectRaw('count(*) filter (where s."group" = ?) as '.$state.'_issues', [$state]);
            $q->selectRaw('coalesce(sum('.PlanningGroup::estimateValue('p').') filter (where s."group" = ?), 0) as '.$state.'_estimate_points', [$state]);
        }
        return (array) $q->first();
    }

    private function distribution(PlanningGroup $group, object $cycle, bool $points): array
    {
        $items = $this->items($group, $cycle);
        $data = [];
        foreach (['assignees' => ['issue_assignees', 'users', 'assignee_id'], 'labels' => ['issue_labels', 'labels', 'label_id']] as $name => [$link, $table, $id]) {
            $query = (clone $items)->leftJoin($link.' as a', function ($join) {
                $join->on('a.issue_id', '=', 'i.id')->on('a.project_id', '=', 'i.project_id')
                    ->on('a.workspace_id', '=', 'i.workspace_id')->whereNull('a.deleted_at');
            })->leftJoin($table.' as d', 'd.id', '=', 'a.'.$id);
            $query->select('d.id as '.$id)->groupBy('d.id');
            if ($name === 'assignees') {
                $query->addSelect('d.display_name')->selectRaw("case when d.avatar_asset_id is null then d.avatar else '/api/assets/v2/static/' || d.avatar_asset_id || '/' end as avatar_url")
                    ->orderBy('d.display_name');
            } else {
                $query->addSelect('d.name as label_name', 'd.color')->orderBy('d.name');
            }
            $unit = $points ? 'estimates' : 'issues';
            $aggregate = $points ? 'sum('.PlanningGroup::estimateValue('p').')' : 'count(*)';
            $query->selectRaw("$aggregate as total_$unit, coalesce($aggregate filter (where i.completed_at is not null), 0) as completed_$unit, coalesce($aggregate filter (where i.completed_at is null), 0) as pending_$unit");
            $data[$name] = $query->get();
        }
        $data['completion_chart'] = (object) [];
        if (!$cycle->start_date || !$cycle->end_date) {
            return $data;
        }
        $amount = $points ? 'sum('.PlanningGroup::estimateValue('p').')' : 'count(*)';
        $dayColumn = DB::connection()->getDriverName() === 'sqlite' ? 'date(i.completed_at)' : "timezone('UTC', i.completed_at)::date";
        $rows = (clone $items)->selectRaw("$dayColumn as day, $amount as value")->groupBy('day')->orderBy('day')->get();
        $pending = $rows->sum('value');
        $days = $rows->whereNotNull('day')->values();
        $index = 0;
        $end = CarbonImmutable::parse($cycle->end_date)->utc()->startOfDay();
        $today = CarbonImmutable::today('UTC');
        $chart = [];
        for ($day = CarbonImmutable::parse($cycle->start_date)->utc()->startOfDay(); $day <= $end; $day = $day->addDay()) {
            $key = $day->toDateString();
            while ($index < $days->count() && $days[$index]->day <= $key) {
                $pending -= $days[$index++]->value;
            }
            $chart[$key] = $day > $today ? null : $pending;
        }
        $data['completion_chart'] = (object) $chart;
        return $data;
    }
}
