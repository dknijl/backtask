<?php

namespace App\Personal;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class UserDashboard
{
    public function __invoke(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $kind = $request->route('kind');
        $today = CarbonImmutable::today('UTC');
        $visible = $scope->issues();
        $activity = fn (int $months) => $scope->own('issue_activities','actor_id')->whereIn('issue_id',(clone $visible)->select('i.id'))
            ->whereDate('created_at','>=',$today->subMonthsNoOverflow($months))->selectRaw('date(created_at) as created_date, count(*) as activity_count')
            ->groupByRaw('date(created_at)')->orderBy('created_date')->get();
        if ($kind === 'activity-graph') return response()->json($activity(6));
        $month = $request->validate(['month'=>'sometimes|integer|between:1,12'])['month'] ?? 1;
        $assigned = (clone $visible)->whereIn('i.id',$scope->own('issue_assignees','assignee_id')->select('issue_id'));
        $completed = (clone $assigned)->whereNotNull('i.completed_at')->whereMonth('i.completed_at',$month);
        $weekField = $kind === 'issues-completed-graph' ? 'week' : 'week_in_month';
        $weeks = [];
        foreach ($completed->selectRaw('date(i.completed_at) as day, count(*) as amount')->groupByRaw('date(i.completed_at)')->get() as $row) {
            $day = CarbonImmutable::parse($row->day,'UTC');
            $week = $weekField === 'week' ? $day->isoWeek() % 4 : intdiv($day->day-1,7)+1;
            $weeks[$week] = ($weeks[$week]??0) + $row->amount;
        }
        ksort($weeks);
        $graph = [];
        foreach ($weeks as $week=>$count) $graph[] = [$weekField=>$week,'completed_count'=>$count];
        if ($kind === 'issues-completed-graph') return response()->json($graph);

        $pending = (clone $assigned)->whereNotIn('s.group',['completed','cancelled']);
        $dated = fn (Builder $items,string $field) => $items->whereNull('i.completed_at')
            ->join('workspaces as w','w.id','=','i.workspace_id')->orderBy('i.'.$field)->orderBy('i.id')
            ->get(['i.id','i.name','w.slug as workspace__slug','i.project_id','i.'.$field]);
        return response()->json([
            'issue_activities'=>$activity(3), 'completed_issues'=>$graph, 'assigned_issues_count'=>(clone $assigned)->count(),
            'pending_issues_count'=>(clone $pending)->count(), 'completed_issues_count'=>(clone $assigned)->where('s.group','completed')->count(),
            'issues_due_week_count'=>(clone $assigned)->whereBetween('i.target_date',[$today->startOfWeek()->toDateString(),$today->endOfWeek()->toDateString()])->count(),
            'state_distribution'=>(clone $assigned)->groupBy('s.group')->select('s.group as state_group')->selectRaw('count(*) as state_count')->orderBy('s.group')->get(),
            'overdue_issues'=>$dated((clone $pending)->where('i.target_date','<',$today->toDateString()),'target_date'),
            'upcoming_issues'=>$dated((clone $pending)->where('i.start_date','>=',$today->toDateString()),'start_date'),
        ],headers:['Cache-Control'=>'private, no-store']);
    }
}
