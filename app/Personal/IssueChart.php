<?php

namespace App\Personal;

use Illuminate\Database\Query\Builder;

final class IssueChart
{
    public function data(Builder $issues, string $axis, ?string $group): array
    {
        [$key, $label] = $this->dimension($issues, $axis, 'x');
        $issues->selectRaw("$key as category, $label as label")->groupByRaw("$key, $label");
        if ($group) {
            [$groupKey, $groupLabel] = $group === $axis ? [$key, $label] : $this->dimension($issues, $group, 'g');
            $issues->selectRaw("$groupKey as subgroup, $groupLabel as sublabel")->groupByRaw("$groupKey, $groupLabel");
        }
        $counts = $issues->selectRaw('count(distinct i.id) as amount')->orderBy('category')->get();
        $data = [];
        $schema = [];
        foreach ($counts as $row) {
            $category = $row->category ?? ($group ? 'none' : 'None');
            $data[$category] ??= ['key' => $category, 'name'=>$row->label ?? 'None','count'=>0];
            $data[$category]['count'] += $row->amount;
            if ($group) {
                $subgroup = $row->subgroup ?? 'none';
                $data[$category][$subgroup] = ($data[$category][$subgroup] ?? 0) + $row->amount;
                $schema[$subgroup] = $row->sublabel ?? 'None';
            }
        }
        return ['data'=>array_values($data),'schema'=>(object) $schema];
    }

    /** Only allow predefined column expressions in chart aggregation SQL. */
    public function dimension(Builder $issues, string $axis, string $prefix): array
    {
        $plain = ['STATES'=>['s.id','s.name'], 'STATE_GROUPS'=>['s."group"','s."group"'],
            'PRIORITY'=>['i.priority','i.priority'],'START_DATE'=>['i.start_date','i.start_date'],
            'TARGET_DATE'=>['i.target_date','i.target_date'], 'CREATED_AT'=>['date(i.created_at)','date(i.created_at)'],
            'COMPLETED_AT'=>['date(i.completed_at)','date(i.completed_at)']];
        if (isset($plain[$axis])) {
            return $plain[$axis];
        }
        if ($axis === 'CREATED_BY') {
            $issues->leftJoin('users as '.$prefix,$prefix.'.id','=','i.created_by_id');
            return [$prefix.'.id',$prefix.'.display_name'];
        }
        if ($axis === 'ESTIMATE_POINTS') {
            $issues->leftJoin('estimate_points as '.$prefix, fn ($j) => $j->on($prefix.'.id','=','i.estimate_point_id')
                ->on($prefix.'.project_id','=','i.project_id')->on($prefix.'.workspace_id','=','i.workspace_id')->whereNull($prefix.'.deleted_at'));
            return [$prefix.'."key"',$prefix.'.value'];
        }
        $linked = ['LABELS'=>['issue_labels','labels','label_id'], 'ASSIGNEES'=>['issue_assignees','users','assignee_id'],
            'CYCLES'=>['cycle_issues','cycles','cycle_id'], 'MODULES'=>['module_issues','modules','module_id']];
        abort_unless(isset($linked[$axis]),400);
        [$table,$targets,$id] = $linked[$axis];
        $link = $prefix.'l';
        $issues->leftJoin("$table as $link", fn ($j) => $j->on($link.'.issue_id','=','i.id')->on($link.'.project_id','=','i.project_id')
            ->on($link.'.workspace_id','=','i.workspace_id')->whereNull($link.'.deleted_at'));
        $issues->leftJoin("$targets as $prefix", function ($join) use ($prefix,$id,$link,$axis) {
            $join->on($prefix.'.id','=',$link.'.'.$id);
            if ($axis !== 'ASSIGNEES') {
                $join->on($prefix.'.project_id','=','i.project_id')->on($prefix.'.workspace_id','=','i.workspace_id')->whereNull($prefix.'.deleted_at');
                return;
            }
            $join->where($prefix.'.is_active',true)->whereExists(function ($q) use ($prefix) {
                $q->selectRaw('1')->from('project_members as assigned_members')->join('workspace_members as assigned_workspace',function ($j) {
                    $j->on('assigned_workspace.workspace_id','=','assigned_members.workspace_id')->on('assigned_workspace.member_id','=','assigned_members.member_id');
                })->whereColumn('assigned_members.project_id','i.project_id')->whereColumn('assigned_members.workspace_id','i.workspace_id')
                    ->whereColumn('assigned_members.member_id',$prefix.'.id')->where('assigned_members.is_active',true)->whereNull('assigned_members.deleted_at')
                    ->where('assigned_workspace.is_active',true)->whereNull('assigned_workspace.deleted_at');
            });
        });
        return [$prefix.'.id', $prefix.($axis === 'ASSIGNEES' ? '.display_name' : '.name')];
    }
}
