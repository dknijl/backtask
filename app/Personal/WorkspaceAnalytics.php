<?php

namespace App\Personal;

use App\Workspaces\Workspaces;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WorkspaceAnalytics
{
    public const STATES = [
        'started_work_items' => 'started',
        'backlog_work_items' => 'backlog',
        'un_started_work_items' => 'unstarted',
        'completed_work_items' => 'completed',
        'cancelled_work_items' => 'cancelled',
    ];

    public function __invoke(Request $request): JsonResponse
    {
        $scope = WorkspaceData::current($request);
        $kind = $request->route('kind');
        abort_unless($kind === 'project-stats' || $scope->workspace->role >= 15, 403);
        $filter = $request->query('project_ids', '');
        $ids = is_array($filter) ? $filter : array_filter(explode(',', (string) $filter));
        abort_unless(collect($ids)->every(fn ($id) => is_string($id) && Str::isUuid($id)), 400);
        $projects = $scope->projects()->when($ids, fn ($q) => $q->whereIn('p.id', $ids));
        $projectIds = (clone $projects)->select('p.id');
        $issues = $scope->issues()->whereIn('p.id', $projectIds);
        $since = $this->period($request->query('date_filter'));
        $byProject = fn ($table) => $scope->projectRows($table)->whereIn('project_id', $projectIds);
        $members = Workspaces::members($scope->workspace->id)->join('users as u','u.id','=','member_id')
            ->where('u.is_active', true)->where('u.is_bot', false);
        $projectMembers = $byProject('project_members')->join('users as u','u.id','=','member_id')
            ->where('project_members.is_active', true)->where('u.is_active', true)->where('u.is_bot', false);
        if ($kind === 'project-stats') {
            $fields = ['total_issues' => clone $issues, 'completed_issues' => (clone $issues)->whereIn('s.group',['completed','cancelled']),
                'total_cycles' => $byProject('cycles'), 'total_modules' => $byProject('modules'), 'total_members' => $projectMembers];
            $requested = array_filter(explode(',', $request->query('fields','')));
            $fields = array_intersect_key($fields, array_flip($requested)) ?: $fields;
            $stats = [];
            foreach ($fields as $key => $query) {
                $field = in_array($key,['total_issues','completed_issues'],true) ? 'i.project_id' : 'project_id';
                $stats[$key] = $query->groupBy($field)->select($field)->selectRaw('count(*) as total')->pluck('total','project_id');
            }
            return response()->json($projects->orderBy('p.name')->pluck('p.id')->map(function ($id) use ($stats) {
                return ['id' => $id] + array_map(fn ($counts) => (int) ($counts[$id] ?? 0), $stats);
            }));
        }
        if ($since) {
            $issues->whereBetween('i.created_at', $since);
        }
        if ($kind === 'advance-analytics-stats') {
            abort_unless($request->query('type','work-items') === 'work-items',400);
            $issues->select('i.project_id', 'p.name as project__name')->groupBy('i.project_id', 'p.name')->orderBy('i.project_id');
            foreach (self::STATES as $key => $group) {
                $issues->selectRaw('count(case when s."group" = ? then 1 end) as '.$key, [$group]);
            }
            return response()->json($issues->get());
        }
        if ($kind === 'advance-analytics-charts') {
            $type = $request->query('type','projects');
            if ($type === 'work-items') {
                return response()->json($this->trend($issues, $since[0] ?? CarbonImmutable::parse($scope->workspace->created_at)));
            }
            if ($type === 'custom-work-items') {
                return response()->json((new IssueChart)->data($issues, $request->query('x_axis','PRIORITY'), $request->query('group_by')));
            }
            abort_unless($type === 'projects',400);
            $counts = ['work_items' => $issues->count()];
            foreach (['cycles'=>'cycles','modules'=>'modules','intake'=>'intake_issues'] as $key => $table) {
                $counts[$key] = $byProject($table)->when($since, fn ($q) => $q->whereBetween('created_at', $since))->count();
            }
            $publicProjects=(clone $projects)->where(fn($q)=>$q->where('pm.role','>=',15)->orWhere('p.guest_view_all_features',true))->select('p.id');
            $counts['pages']=$scope->pages()->when($ids,fn($q)=>$q->whereIn('p.id',$ids))
                ->when($since,fn($q)=>$q->whereBetween('e.created_at',$since))->distinct()->count('e.id');
            $counts['views']=$byProject('issue_views')->where(fn($q)=>$q->where('owned_by_id',$scope->actor)
                ->orWhere(fn($q)=>$q->where('access',1)->whereIn('project_id',$publicProjects)))
                ->when($since,fn($q)=>$q->whereBetween('created_at',$since))->count();
            $roster=$ids ? $projectMembers : $members;
            $memberTable=$ids ? 'project_members' : 'workspace_members';
            $counts['members']=$roster->when($since, fn($q)=>$q->whereBetween($memberTable.'.created_at',$since))->distinct()->count('member_id');
            $rows = [];
            foreach ($counts as $key => $count) {
                $rows[] = ['key' => $key, 'name' => Str::headline($key), 'count'=>$count];
            }
            return response()->json($rows);
        }
        $tab = $request->query('tab','overview');
        abort_unless(in_array($tab,['overview','work-items'],true),400);
        $counts = ['total_work_items'=>['count'=>$issues->count()]];
        if ($tab === 'work-items') {
            foreach (self::STATES as $key => $group) {
                if ($group !== 'cancelled') {
                    $counts[$key] = ['count'=>(clone $issues)->where('s.group',$group)->count()];
                }
            }
            return response()->json($counts);
        }
        $users = $ids ? $projectMembers : $members;
        $table = $ids ? 'project_members' : 'workspace_members';
        if ($since) {
            $users->whereBetween($table.'.created_at', $since);
            $projects->whereBetween('p.created_at', $since);
        }
        $counts['total_users'] = ['count'=>(clone $users)->distinct()->count('member_id')];
        foreach (['total_admins'=>20,'total_members'=>15,'total_guests'=>5] as $key => $role) {
            $counts[$key] = ['count'=>(clone $users)->where($table.'.role',$role)->distinct()->count('member_id')];
        }
        $counts['total_projects'] = ['count'=>$projects->count()];
        foreach (['total_cycles'=>'cycles','total_intake'=>'intake_issues'] as $key=>$table) {
            $counts[$key] = ['count'=>$byProject($table)->when($since,fn ($q) => $q->whereBetween('created_at',$since))->count()];
        }
        return response()->json($counts);
    }

    public static function period(?string $name): ?array
    {
        if (!$name || $name === 'all_time') {
            return null;
        }
        $days = ['yesterday'=>1,'last_7_days'=>7,'last_30_days'=>30,'last_3_months'=>90][$name] ?? null;
        if (!$days) {
            return null;
        }
        $today = CarbonImmutable::today('UTC');
        return [$today->subDays($days), ($name === 'yesterday' ? $today->subDay() : $today)->endOfDay()];
    }

    public static function trend(Builder $issues, CarbonImmutable $start, ?CarbonImmutable $dailyEnd = null): array
    {
        $month = $dailyEnd ? 'date(analysis_links.joined_at)' : (DB::connection()->getDriverName() === 'pgsql'
            ? "to_char(i.created_at at time zone 'UTC', 'YYYY-MM-01')" : "strftime('%Y-%m-01', i.created_at)");
        $counts = $issues->selectRaw($month.' as month, count(*) as created')
            ->selectRaw('count(case when s."group" = ? then 1 end) as completed', ['completed'])
            ->groupByRaw($month)->get()->keyBy('month');
        $data = [];
        $last = $dailyEnd ? $dailyEnd->startOfDay() : CarbonImmutable::now('UTC')->startOfMonth();
        for ($date = $dailyEnd ? $start->startOfDay() : $start->startOfMonth(); $date <= $last; $date = $dailyEnd ? $date->addDay() : $date->addMonth()) {
            $key = $date->toDateString();
            $row = $counts->get($key);
            $data[] = ['key'=>$key,'name'=>$key,'count'=>(int) ($row->created ?? 0) + ($dailyEnd ? (int)($row->completed ?? 0) : 0),
                'completed_issues'=>(int) ($row->completed ?? 0),'created_issues'=>(int) ($row->created ?? 0)];
        }
        return ['data'=>$data,'schema'=>['completed_issues'=>'completed_issues','created_issues'=>'created_issues']];
    }
}
