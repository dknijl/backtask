<?php

namespace App\Personal;

use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ProjectAnalytics
{
    public function __invoke(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $kind = $request->route('kind');
        abort_if($kind !== 'advance-analytics-charts' && $access->project->role < 15, 403);
        $issues = WorkItemRead::query($access)->select([]);
        $group = $this->group($request, $access, $issues);
        $period = WorkspaceAnalytics::period($request->query('date_filter'));
        if ($period && !($group && $kind==='advance-analytics-charts' && $request->query('type')==='work-items')) {
            $issues->whereBetween('i.created_at', $period);
        }
        if ($kind === 'advance-analytics') {
            $states = $issues->groupBy('s.group')->select('s.group')->selectRaw('count(*) as n')->pluck('n','group');
            $data = ['total_work_items'=>['count'=>$states->sum()]];
            foreach (WorkspaceAnalytics::STATES as $key=>$state) {
                if ($state !== 'cancelled') $data[$key] = ['count'=>(int)($states[$state]??0)];
            }
        } elseif ($kind === 'advance-analytics-stats') {
            abort_unless($request->query('type','work-items') === 'work-items',400);
            $data = $this->assigneeStats($issues);
        } else {
            $data = match ($request->query('type')) {
                'custom-work-items' => (new IssueChart)->data($issues,$request->query('x_axis','PRIORITY'),$request->query('group_by')),
                'work-items' => $this->trend($access,$issues,$period,$group),
                default => abort(400),
            };
        }
        return response()->json($data, headers:['Cache-Control'=>'private, no-store']);
    }

    private function group(Request $request, ProjectAccess $access, Builder $issues): ?object
    {
        foreach (['cycle'=>'end_date','module'=>'target_date'] as $kind=>$end) {
            $id = $request->query($kind.'_id');
            if ($id === null || $id === '') continue;
            abort_unless(is_string($id) && Str::isUuid($id),400);
            $scope = ['workspace_id'=>$access->project->workspace_id,'project_id'=>$access->project->id];
            $group = DB::table($kind.'s')->where($scope)->where('id',$id)->whereNull('deleted_at')->whereNull('archived_at')
                ->first(['start_date',$end.' as end_date']) ?? abort(404);
            $links = DB::table($kind.'_issues')->where($scope)->where($kind.'_id',$id)->whereNull('deleted_at')
                ->groupBy('issue_id')->select('issue_id')->selectRaw('min(created_at) as joined_at');
            $issues->joinSub($links,'analysis_links','analysis_links.issue_id','=','i.id');
            return $group;
        }
        return null;
    }

    private function trend(ProjectAccess $access, Builder $issues, ?array $period, ?object $group): array
    {
        if ($group && (!$group->start_date || !$group->end_date)) return ['data'=>[],'schema'=>(object)[]];
        $start = $group->start_date ?? $period[0] ?? DB::table('projects')->where('id',$access->project->id)->value('created_at');
        return WorkspaceAnalytics::trend($issues, CarbonImmutable::parse($start), $group ? CarbonImmutable::parse($group->end_date) : null);
    }

    private function assigneeStats(Builder $issues): array
    {
        $rows = (new IssueChart)->data($issues, 'ASSIGNEES', 'STATE_GROUPS')['data'];
        $ids = array_filter(array_column($rows,'key'), fn ($id)=>Str::isUuid($id));
        $users = DB::table('users')->whereIn('id',$ids)->get(['id','avatar','avatar_asset_id'])->keyBy('id');
        $result = [];
        foreach ($rows as $row) {
            $user = $users->get($row['key']);
            $entry = ['assignee_id'=>$user?->id,'display_name'=>$user ? $row['name'] : null,
                'avatar_url'=>$user?->avatar_asset_id ? '/api/assets/v2/static/'.$user->avatar_asset_id.'/' : $user?->avatar];
            foreach (WorkspaceAnalytics::STATES as $key=>$state) $entry[$key] = (int) ($row[$state]??0);
            $result[] = $entry;
        }
        usort($result,fn($a,$b)=>strcmp($a['display_name']??'', $b['display_name']??''));
        return $result;
    }
}
