<?php

namespace App\Backtask;

use App\Exports\ExportFormat;
use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemController;
use App\WorkItems\WorkItemRead;
use App\WorkItems\WorkItemWrite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class IssueChart
{
    public function edit(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $scope=ProjectAccess::resolve($request,true);
            abort_unless(WorkspaceMode::enabled($scope->project->workspace_id),404);
            $row=WorkItemRead::one($scope,'id',$request->route('issue'));
            $scope->mayWrite($row);
            $input=$request->validate(['previous'=>'required|array:state_id,start_date,target_date','changes'=>'required|array:state_id,start_date,target_date']);
            $keys=array_keys($input['changes']);
            sort($keys);
            $prior=array_keys($input['previous']);
            sort($prior);
            abort_unless($keys===$prior && ($keys===['state_id'] || $keys===['start_date','target_date']),422);
            foreach ($input['previous'] as $field=>$expected) {
                if ($row->$field!==$expected) return response()->json(['error'=>'version_conflict'],409);
            }
            $write=clone $request;
            $write->setJson(new \Symfony\Component\HttpFoundation\InputBag($input['changes']));
            $write->replace($input['changes']);
            $saved=app(WorkItemWrite::class)->save($write);
            return response()->json(WorkItemRead::resource($saved,false));
        },3);
    }

    public function order(Request $request): JsonResponse
    {
        return DB::transaction(function () use ($request) {
            $scope=ProjectAttributes::access($request,true);
            abort_unless($scope->project->role>=15,403);
            $input=$request->validate(['neighbour'=>'required|uuid','state'=>'required|uuid','rank'=>'required|numeric','neighbour_rank'=>'required|numeric']);
            $id=$request->route('issue');
            abort_if($id===$input['neighbour'],422);
            $lane=WorkItemRead::query($scope)->where('i.state_id',$input['state'])->select('i.id','i.sort_order')->orderBy('i.sort_order')->orderBy('i.id')->get()->keyBy('id');
            $item=$lane->get($id);$peer=$lane->get($input['neighbour']);
            abort_unless($item && $peer && (float)$item->sort_order===(float)$input['rank'] && (float)$peer->sort_order===(float)$input['neighbour_rank'],409);
            $write=DB::table('issues')->where('project_id',$scope->project->id)->where('state_id',$input['state']);
            if((float)$item->sort_order===(float)$peer->sort_order){
                // Older databases can have duplicate ranks. Establish the existing visible order before swapping.
                $rank=0;
                foreach($lane as $member){
                    $rank+=10000;$member->sort_order=$rank;
                    (clone $write)->where('id',$member->id)->update(['sort_order'=>$rank]);
                }
            }
            foreach([[$id,$peer->sort_order],[$peer->id,$item->sort_order]] as [$key,$next]){
                (clone $write)->where('id',$key)->update(['sort_order'=>$next,'updated_at'=>now(),'updated_by_id'=>$scope->actor]);
            }
            return response()->json(['id'=>$id,'sort_order'=>$peer->sort_order]);
        },3);
    }

    public function download(Request $request): BinaryFileResponse|JsonResponse
    {
        $scope=ProjectAccess::resolve($request);
        abort_unless(WorkspaceMode::enabled($scope->project->workspace_id),404);
        $query=WorkItemRead::query($scope);
        app(WorkItemController::class)->filter($request,$scope,$query);
        $order=$request->query('order_by','-created_at');
        $column=ltrim($order,'-');
        abort_unless(in_array($column,['created_at','updated_at','name','sequence_id','sort_order','target_date','start_date'],true),422);
        $query->select(['i.id','i.sequence_id','i.name','i.priority','i.start_date','i.target_date','s.name as state_name'])
            ->orderBy('i.'.$column,str_starts_with($order,'-')?'desc':'asc')->orderBy('i.id');
        $comments=$request->boolean('comments');
        $rows=(function() use($scope,$query,$comments) {
            foreach($query->lazy(200) as $row){
                $record=['課題キー'=>$scope->project->identifier.'-'.$row->sequence_id,'件名'=>$row->name,'状態'=>$row->state_name,
                    '優先度'=>$row->priority,'開始日'=>$row->start_date,'期限日'=>$row->target_date];
                if($comments){
                    $record['コメント']=DB::table('issue_comments')->where('workspace_id',$scope->project->workspace_id)
                        ->where('project_id',$scope->project->id)->where('issue_id',$row->id)->whereNull('deleted_at')
                        ->orderBy('created_at')->orderBy('id')->pluck('comment_stripped')->implode("\n");
                }
                yield $record;
            }
        })();
        if($request->route('format')==='print') return response()->json(['rows'=>iterator_to_array($rows,false)],200,['Cache-Control'=>'private, no-store']);
        $dir=storage_path('framework/cache/exports');
        File::ensureDirectoryExists($dir,0700);
        $name=(string)Str::uuid();
        $format=$request->route('format');
        try {
            $path=ExportFormat::write($dir,$name,$format,$rows);
            return response()->download($path,$scope->project->identifier.'-issues.'.$format,[
                'Content-Type'=>$format==='csv'?'text/csv; charset=UTF-8':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control'=>'private, no-store',
            ])->deleteFileAfterSend();
        } catch(\Throwable $failure) {
            File::delete("$dir/$name.$format");
            throw $failure;
        } finally {
            File::delete("$dir/$name.xml","$dir/$name.$format.zip");
        }
    }
}
