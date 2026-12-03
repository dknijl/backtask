<?php

namespace App\Personal;

use App\WorkItems\ProjectAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class AnalyticPlot
{
    private const AXES=['state_id'=>'STATES','state__group'=>'STATE_GROUPS','labels__id'=>'LABELS','assignees__id'=>'ASSIGNEES','estimate_point__value'=>'ESTIMATE_POINTS',
        'issue_cycle__cycle_id'=>'CYCLES','issue_module__module_id'=>'MODULES','priority'=>'PRIORITY','start_date'=>'START_DATE','target_date'=>'TARGET_DATE','created_at'=>'CREATED_AT','completed_at'=>'COMPLETED_AT'];
    private const EXTRAS=['state_id'=>'state_details','labels__id'=>'label_details','assignees__id'=>'assignee_details','issue_cycle__cycle_id'=>'cycle_details','issue_module__module_id'=>'module_details'];

    public static function axes(array $input): array
    {
        $x=$input['x_axis']??null;
        $y=$input['y_axis']??null;
        $segment=$input['segment']??null;
        if (!is_string($x)||!isset(self::AXES[$x])||!in_array($y,['issue_count','estimate'],true)) {
            ProjectAccess::reject(['error'=>'x-axis and y-axis dimensions are required and the values should be valid'],400);
        }
        if ($segment && (!is_string($segment)||!isset(self::AXES[$segment])||$x===$segment)) {
            ProjectAccess::reject(['error'=>'Both segment and x axis cannot be same and segment should be valid'],400);
        }
        return [$x,$y,$segment?:null];
    }

    public static function build(WorkspaceData $scope,array $input,?array $savedFilter=null): array
    {
        [$axis,$measure,$segment]=self::axes($input);
        $q=$scope->issues();
        if ($savedFilter!==null) ReportFilters::stored($savedFilter,$q);
        else ReportFilters::apply($input,$q);
        $total=(clone $q)->count();
        $x=self::dimension($q,$axis,'x');
        $g=$segment?self::dimension($q,$segment,'g'):'NULL';
        $value=$measure==='estimate'?(new IssueChart)->dimension($q,'ESTIMATE_POINTS','v')[1]:'NULL';
        $rows=$q->select('i.id')->selectRaw("$x as dimension,$g as segment,$value as value")->whereNotNull(DB::raw($x))->distinct()->cursor();
        $groups=$ids=[];
        foreach ($rows as $row) {
            $category=(string)$row->dimension;
            $key=(string)$row->segment;
            if (!isset($groups[$category][$key])) {
                $groups[$category][$key]=['dimension'=>$row->dimension]+($segment?['segment'=>$row->segment]:[])+[$measure==='estimate'?'estimate':'count'=>$measure==='estimate'?null:0];
            }
            if ($measure==='estimate') {
                if (preg_match('/^ *([0-9]+\.?[0-9]*|\.[0-9]+) *$/D',(string)$row->value)) $groups[$category][$key]['estimate']+=(float)$row->value;
            } else $groups[$category][$key]['count']++;
            if (isset(self::EXTRAS[$axis])) $ids[$axis][$category]=true;
            if (isset(self::EXTRAS[$segment])&&$row->segment!==null) $ids[$segment][$key]=true;
        }
        $priority=['low'=>0,'medium'=>1,'high'=>2,'urgent'=>3,'none'=>4];
        uksort($groups,fn($a,$b)=>$axis==='priority'?($priority[$a]??5)<=>($priority[$b]??5):strcmp((string)$a,(string)$b));
        $extras=[];
        foreach(self::EXTRAS as $field=>$name) $extras[$name]=in_array($field,[$axis,$segment],true)?self::details($field,array_keys($ids[$field]??[])):(object)[];
        return ['total'=>$total,'distribution'=>(object)array_map(fn($group)=>array_values($group),$groups),'extras'=>$extras];
    }

    private static function dimension(Builder $query,string $axis,string $prefix): string
    {
        [$id,$label]=(new IssueChart)->dimension($query,self::AXES[$axis],$prefix);
        if ($axis==='estimate_point__value') return $label;
        if (!in_array($axis,['start_date','target_date','created_at','completed_at'],true)) return $id;
        return DB::getDriverName()==='pgsql'?"to_char(i.$axis,'YYYY-FMMM')":"strftime('%Y',i.$axis) || '-' || CAST(strftime('%m',i.$axis) as integer)";
    }

    private static function details(string $field,array $ids): array
    {
        [$table,$name]=match($field){'state_id'=>['states','state'],'labels__id'=>['labels','labels'],'assignees__id'=>['users','assignees'],
            'issue_cycle__cycle_id'=>['cycles','issue_cycle__cycle'],default=>['modules','issue_module__module']};
        $values=[];
        foreach(array_chunk($ids,500) as $chunk) {
            foreach(DB::table($table)->whereIn('id',$chunk)->orderBy('id')->get() as $row) {
                if($table==='users'){
                    if(!$row->avatar && !$row->avatar_asset_id)continue;
                    $values[]=[$field=>$row->id,'assignees__first_name'=>$row->first_name,'assignees__last_name'=>$row->last_name,
                        'assignees__display_name'=>$row->display_name,'assignees__avatar_url'=>$row->avatar_asset_id?'/api/assets/v2/static/'.$row->avatar_asset_id.'/':$row->avatar];
                } else {
                    $entry=[$field=>$row->id,$name.'__name'=>$row->name];
                    if(isset($row->color)&&in_array($table,['states','labels'],true))$entry[$name.'__color']=$row->color;
                    $values[]=$entry;
                }
            }
        }
        return $values;
    }
}
