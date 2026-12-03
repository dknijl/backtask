<?php
namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemRead;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

final class IssueRecovery
{
    public static function remember(ProjectAccess $scope,array $ids):void
    {
        if(!WorkspaceMode::enabled($scope->project->workspace_id))return;
        foreach(WorkItemRead::query($scope, null)->whereIn('i.id',$ids)->get() as $row){
            $data=WorkItemRead::resource($row,false);
            $snapshot=array_intersect_key($data,array_flip(['category_ids','version_ids','milestone_ids','custom_fields']));
            foreach(['cycle','module'] as $kind)$snapshot[$kind]=DB::table($kind.'_issues')->where('project_id',$scope->project->id)
                ->where('issue_id',$row->id)->whereNull('deleted_at')->pluck('id')->all();
            DB::table('backtask_issue_recoveries')->updateOrInsert(['issue_id'=>$row->id],['snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR)]);
        }
    }

    public function handle(Request $request):JsonResponse
    {
        return DB::transaction(function() use($request){
            $scope=ProjectAttributes::access($request,true);
            abort_unless($scope->project->role===20,403);
            $trash=DB::table('issues')->where('project_id',$scope->project->id)->where('workspace_id',$scope->project->workspace_id)->whereNotNull('deleted_at');
            if($request->isMethod('GET'))return response()->json($trash->orderByDesc('deleted_at')->get(['id','name','sequence_id','deleted_at'])
                ->map(fn($row)=>(array)$row + \App\Maintenance\TrashRetention::recoveryFields($row->deleted_at)));
            $row=$trash->where('id',$request->route('issue'))->lockForUpdate()->firstOrFail();
            abort_unless(\App\Maintenance\TrashRetention::recoveryFields($row->deleted_at)['may_restore'],410);
            $snapshot=json_decode(DB::table('backtask_issue_recoveries')->where('issue_id',$row->id)->value('snapshot')??'{}',true,flags:JSON_THROW_ON_ERROR);
            $trash->update(['deleted_at'=>null,'updated_at'=>now(),'updated_by_id'=>$scope->actor]);
            foreach(['category_ids'=>'categories','version_ids'=>'versions','milestone_ids'=>'versions'] as $field=>$catalog){
                $values=DB::table('backtask_'.$catalog)->where('project_id',$scope->project->id)->whereIn('id',$snapshot[$field]??[])
                    ->when($catalog==='versions',fn($q)=>$q->where('archived',false))->pluck('id')->all();
                IssueAttributes::assign($scope,$row->id,[$field=>$values]);
            }
            $definitions=collect(CustomFields::catalog($scope->project->id))->pluck('id')->all();
            $values=array_intersect_key($snapshot['custom_fields']??[],array_flip($definitions));
            CustomFields::assign($scope,'issue',$row->id,$row->type_id,$values,false);
            foreach(['cycle','module'] as $kind){
                DB::table($kind.'_issues')->where('issue_id',$row->id)->whereIn('id',$snapshot[$kind]??[])
                    ->whereIn($kind.'_id',DB::table($kind.'s')->where('project_id',$scope->project->id)->whereNull('deleted_at')->select('id'))
                    ->update(['deleted_at'=>null,'updated_at'=>now(),'updated_by_id'=>$scope->actor]);
            }
            DB::table('backtask_issue_recoveries')->where('issue_id',$row->id)->delete();
            return response()->json(['id'=>$row->id]);
        },3);
    }
}
