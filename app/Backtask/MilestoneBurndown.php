<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class MilestoneBurndown
{
    public function __invoke(Request $request): JsonResponse
    {
        $scope=ProjectAccess::resolve($request);
        abort_unless(WorkspaceMode::enabled($scope->project->workspace_id),404);
        $milestone=DB::table('backtask_versions')->where('project_id',$scope->project->id)->where('id',$request->route('milestone'))->firstOrFail();
        $zone=DB::table('users')->where('id',$scope->actor)->value('user_timezone') ?: 'UTC';
        $today=CarbonImmutable::today($zone);
        if(!$milestone->start_date || !$milestone->due_date) return response()->json(['points'=>[],'planned'=>false]);
        $start=CarbonImmutable::parse($milestone->start_date,$zone);
        $end=CarbonImmutable::parse($milestone->due_date,$zone);
        $span=(int)$start->diffInDays($end);
        $visible=WorkItemRead::query($scope)->join('backtask_issue_versions as v','v.issue_id','=','i.id')
            ->where('v.version_id',$milestone->id)->where('v.usage','milestone');
        $items=(clone $visible)->select('i.id','i.created_at','s.group')->get();
        $groups=DB::table('states')->where('project_id',$scope->project->id)->pluck('group','id');
        $remaining=0;$unknown=0;$open=[];$events=[];
        foreach($items as $item){
            $open[$item->id]=$item->group===null?null:$item->group!=='completed';
            $remaining+=(int)$open[$item->id];$unknown+=(int)($open[$item->id]===null);
            $events[]=['at'=>CarbonImmutable::parse($item->created_at,'UTC')->utc()->format('Y-m-d H:i:s.u'),'issue'=>$item->id,'created'=>true,'before'=>false];
        }
        $history=DB::table('issue_activities')->where('project_id',$scope->project->id)->where('workspace_id',$scope->project->workspace_id)
            ->whereNull('deleted_at')->where('field','state')->whereIn('issue_id',(clone $visible)->select('i.id'))
            ->where('created_at','>=',$start->utc())->get(['issue_id','created_at','old_identifier']);
        foreach($history as $event){
            $group=$groups->get($event->old_identifier);
            $events[]=['at'=>CarbonImmutable::parse($event->created_at,'UTC')->utc()->format('Y-m-d H:i:s.u'),'issue'=>$event->issue_id,'created'=>false,'before'=>$group===null?null:$group!=='completed'];
        }
        // Undo more recent events first. A state transition at creation is undone before removing its issue.
        usort($events,static fn($a,$b)=>strcmp($b['at'],$a['at']) ?: ($a['created']<=>$b['created']));
        $index=0;$points=[];$step=max(1,(int)ceil($span/90));
        for($offset=$span;;$offset=max(0,$offset-$step)){
            $day=$start->addDays($offset);$cutoff=$day->endOfDay()->utc()->format('Y-m-d H:i:s.u');
            while(isset($events[$index]) && $events[$index]['at']>$cutoff){
                $event=$events[$index++];$id=$event['issue'];
                $remaining-=(int)$open[$id];$unknown-=(int)($open[$id]===null);
                $open[$id]=$event['before'];$remaining+=(int)$open[$id];$unknown+=(int)($open[$id]===null);
            }
            $points[]=['day'=>$day->toDateString(),'ideal'=>round($items->count()*(1-$offset/max(1,$span)),1),
                'remaining'=>$day->lte($today) && !$unknown?$remaining:null,'missing'=>$day->lte($today)?$unknown:0];
            if(!$offset)break;
        }
        return response()->json(['planned'=>true,'total'=>$items->count(),'timezone'=>$zone,'points'=>array_reverse($points)]);
    }
}
