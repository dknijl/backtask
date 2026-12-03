<?php

namespace App\Personal;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class ReportOverview
{
    public static function build(WorkspaceData $scope,array $input): array
    {
        $base=$scope->issues();
        ReportFilters::apply($input,$base);
        $open=(clone $base)->whereIn('s.group',['backlog','unstarted','started']);
        $states=static fn(Builder $q)=>$q->select('s.group as state_group')->selectRaw('count(*) as state_count')->groupBy('s.group')->orderBy('s.group')->get();
        $year=now('UTC')->year;
        $month=DB::getDriverName()==='pgsql'?'cast(extract(month from i.completed_at) as integer)':"cast(strftime('%m',i.completed_at) as integer)";
        $monthly=(clone $base)->whereYear('i.completed_at',$year)->selectRaw("$month as month,count(*) as count")->groupByRaw($month)->orderBy('month')->get();
        return ['total_issues'=>(clone $base)->count(),'total_issues_classified'=>$states(clone $base),
            'open_issues'=>(clone $open)->count(),'open_issues_classified'=>$states(clone $open),'issue_completed_month_wise'=>$monthly,
            'most_issue_created_user'=>self::people(clone $base,'created_by',5),
            'most_issue_closed_user'=>self::people((clone $base)->whereNotNull('i.completed_at'),'assignees',5),
            'pending_issue_user'=>self::people((clone $base)->whereNull('i.completed_at'),'assignees'),
            'total_estimate_sum'=>(clone $base)->selectRaw('sum(i.point) as total')->value('total'),
            'open_estimate_sum'=>(clone $open)->selectRaw('sum(i.point) as total')->value('total')];
    }

    private static function people(Builder $query,string $field,?int $limit=null): array
    {
        if ($field==='created_by') $query->join('users as person','person.id','=','i.created_by_id');
        else (new IssueChart)->dimension($query,'ASSIGNEES','person');
        if ($limit) $query->whereNotNull('person.id')->limit($limit);
        $fields=['id','first_name','last_name','display_name','avatar','avatar_asset_id'];
        $columns=array_map(fn($name)=>'person.'.$name,$fields);
        $rows=$query->select($columns)->selectRaw('count(distinct i.id) as amount')->groupBy(...$columns)->orderByDesc('amount')->orderBy('person.id')->get();
        $result=[];
        foreach($rows as $user) {
            $entry=['count'=>(int)$user->amount];
            foreach(['id','first_name','last_name','display_name'] as $key)$entry[$field.'__'.$key]=$user->$key;
            $entry[$field.'__avatar_url']=$user->avatar_asset_id?'/api/assets/v2/static/'.$user->avatar_asset_id.'/':$user->avatar;
            $result[]=$entry;
        }
        return $result;
    }
}
