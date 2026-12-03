<?php

namespace App\Personal;

use App\Views\ViewFilters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;

final class ReportFilters
{
    private const LISTS=['state','state_group','estimate_point','priority','parent','labels','assignees','mentions','created_by','project','cycle','module','subscriber'];
    private const DATES=['created_at','updated_at','start_date','target_date','completed_at'];

    private const EMPTY_RELATIONS = ['labels'=>'issue_labels','assignees'=>'issue_assignees','issue_cycle__cycle_id'=>'cycle_issues',
        'issue_module__module_id'=>'module_issues'];
    private const EMPTY_KEYS = ['parent'=>'parent','created_by'=>'created_by','labels'=>'labels','assignees'=>'assignees',
        'cycle'=>'issue_cycle__cycle_id','module'=>'issue_module__module_id'];

    private static function emptyField(string $key, bool $empty, Builder $issues): void
    {
        if (isset(self::EMPTY_RELATIONS[$key])) {
            $links = fn($q)=>$q->selectRaw('1')->from(self::EMPTY_RELATIONS[$key].' as link')->whereColumn('link.issue_id','i.id')
                ->whereColumn('link.workspace_id','i.workspace_id')->whereColumn('link.project_id','i.project_id')->whereNull('link.deleted_at');
            $issues->whereExists($links, not:$empty);
            return;
        }
        $column = match ($key) { 'parent'=>'parent_id','created_by'=>'created_by_id','start_date','target_date'=>$key, default=>abort(400) };
        $issues->whereNull('i.'.$column,not:!$empty);
    }

    /** Restored views may contain a saved Django query independent of their editable query_dict. */
    public static function stored(array $conditions, Builder $issues): void
    {
        $aliases=['state__group'=>'state_group','issue_cycle__cycle_id'=>'cycle','issue_module__module_id'=>'module','issue_mention__mention_id'=>'mention','issue_mention__mention__id'=>'mention',
            'issue_subscribers__subscriber_id'=>'subscriber'];
        foreach ($conditions as $field=>$value) {
            if (str_ends_with($field,'__in')) {
                $key=substr($field,0,-4);
                if ($key==='issue_intake__status') self::apply(['intake_status'=>$value],$issues);
                else ViewFilters::apply([($aliases[$key]??$key)=>$value],$issues);
            } elseif ($field==='name__icontains') ViewFilters::apply(['name'=>$value],$issues);
            elseif (str_ends_with($field,'__isnull') && in_array($key=substr($field,0,-8),[...self::EMPTY_KEYS,'start_date','target_date'],true)) {
                self::emptyField($key,(bool)$value,$issues);
            }
            elseif (preg_match('/^(created_at|updated_at|completed_at|start_date|target_date)(?:__date)?(?:__(gte|lte|contains))?$/D',$field,$m)) {
                $issues->whereDate('i.'.$m[1],match($m[2]??null){'gte'=>'>=','lte'=>'<=',default=>'='},$value);
            } elseif(!in_array($field,['label_issue__deleted_at__isnull','issue_assignee__deleted_at__isnull','issue_cycle__deleted_at__isnull','issue_module__deleted_at__isnull','issue_subscribers__deleted_at__isnull','issue_mention__deleted_at__isnull'],true)||!$value) {
                abort(400,'Unsupported saved report filter');
            }
        }
    }

    public static function apply(array $input, ?Builder $issues=null): array
    {
        abort_if(!empty($input['logged_by']),400,'This edition has no work-log source.');
        $filters=[]; $empty=[];
        foreach (self::LISTS as $field) {
            $value=$input[$field]??null;
            if (!$value || $value==='null') continue;
            $values=is_string($value)?array_values(array_diff(explode(',',$value),['null',''])):$value;
            if(isset(self::EMPTY_KEYS[$field]) && is_array($values) && in_array('None',$values,true)) {
                $key=self::EMPTY_KEYS[$field];
                $empty[$key.'__isnull']=true;
                if ($issues) self::emptyField($key,true,$issues);
                $values=array_values(array_diff($values,['None']));
            }
            $filters[$field==='mentions'?'mention':$field]=$values;
        }
        if (!empty($input['name'])) $filters['name']=$input['name'];
        if ($type=$input['type']??null) {
            $filters['state_group']=match($type){'active'=>['unstarted','started'],'backlog'=>['backlog'],default=>['backlog','unstarted','started','completed','cancelled']};
        }
        $compiled=$empty+ViewFilters::apply($filters,$issues);
        foreach (self::DATES as $field) {
            if (empty($input[$field])) continue;
            $terms=is_array($input[$field])?$input[$field]:explode(',',$input[$field]);
            foreach ($terms as $term) {
                abort_unless(is_string($term),400);
                [$day,$bound,$relative]=array_pad(explode(';',$term,3),3,'');
                if (preg_match('/^(\d{1,3})_(weeks|months)$/D',$day,$match)) {
                    $days=(int)$match[1]*($match[2]==='weeks'?7:30);
                    $day=CarbonImmutable::today('UTC')->addDays($relative==='fromnow'?$days:-$days)->toDateString();
                }
                $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$day);
                abort_unless($date&&$date->format('Y-m-d')===$day,400);
                $op=$bound===''?'=':($bound==='after'?'>=':'<=');
                $issues?->whereDate('i.'.$field,$op,$day);
                $compiled[$field.(str_ends_with($field,'_at')?'__date':'').match($op){'>='=>'__gte','<='=>'__lte',default=>''}]=$day;
            }
        }
        if (in_array($input['sub_issue']??null,[false,'false'],true)) {
            $compiled['parent__isnull']=true;
            $issues?->whereNull('i.parent_id');
        }
        if (in_array($input['start_target_date']??null,[true,'true'],true)) {
            foreach (['start_date','target_date'] as $field) {$compiled[$field.'__isnull']=false;$issues?->whereNotNull('i.'.$field);}
        }
        foreach (['intake_status','inbox_status'] as $name) {
            if (empty($input[$name])) continue;
            $status=$input[$name];
            $status=is_array($status)?$status:explode(',',$status);
            abort_unless(collect($status)->every(fn($n)=>is_numeric($n)&&in_array((int)$n,[-2,-1,0,1,2],true)),400);
            $compiled['issue_intake__status__in']=$status;
            $issues?->whereExists(fn($q)=>$q->selectRaw('1')->from('intake_issues as intake')->whereColumn('intake.issue_id','i.id')->whereColumn('intake.project_id','i.project_id')->whereNull('intake.deleted_at')->whereIn('intake.status',$status));
        }
        return $compiled;
    }
}
