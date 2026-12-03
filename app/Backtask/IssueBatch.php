<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use App\WorkItems\WorkItemController;
use App\WorkItems\WorkItemRead;
use App\WorkItems\WorkItemWrite;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class IssueBatch
{
    private const FIELDS = ['name','priority','state_id','start_date','target_date','assignee_ids','label_ids'];
    private function revision(object $issue): string
    {
        $values=WorkItemRead::resource($issue,false);
        return hash('sha256',json_encode(array_intersect_key($values,array_flip([...self::FIELDS,'updated_at'])),JSON_THROW_ON_ERROR));
    }
    private function scope(Request $request, bool $lock = false): ProjectAccess
    {
        $scope=ProjectAccess::resolve($request,$lock);
        abort_unless(WorkspaceMode::enabled($scope->project->workspace_id),404);
        abort_unless($scope->project->role >= 15,403);
        return $scope;
    }

    private function validateRow(array $data, bool $create): ?string
    {
        if (array_diff(array_keys($data), self::FIELDS) || !$data) return 'invalid_fields';
        $rules=['name'=>[$create?'required':'sometimes','string','max:255'],'priority'=>'sometimes|in:none,low,medium,high,urgent',
            'state_id'=>'sometimes|uuid','start_date'=>'nullable|date_format:Y-m-d','target_date'=>'nullable|date_format:Y-m-d',
            'assignee_ids'=>'sometimes|array', 'label_ids'=>'sometimes|array','assignee_ids.*'=>'uuid','label_ids.*'=>'uuid'];
        $validator=Validator::make($data,$rules);
        if($validator->fails()) return $validator->errors()->first();
        if (!empty($data['start_date']) && !empty($data['target_date']) && $data['target_date']<$data['start_date']) return 'invalid_date_range';
        return null;
    }

    public function preview(Request $request): JsonResponse
    {
        return DB::transaction(function() use($request): JsonResponse {
            $scope=$this->scope($request,true);
            $input=$request->validate(['kind'=>'required|in:import,update','rows'=>'required_if:kind,import|array|max:1000',
                'rows.*'=>'array','changes'=>'required_if:kind,update|array','ids'=>'nullable|array|max:10000','ids.*'=>'uuid',
                'all_matching'=>'boolean','filters'=>'nullable|array']);
            $create=$input['kind']==='import';
            $batch=(string)Str::uuid();
            DB::table('backtask_batches')->insert(['id'=>$batch,'actor_id'=>$scope->actor,'project_id'=>$scope->project->id,'kind'=>$input['kind']]);
            $rows=[];
            if ($create) {
                foreach ($input['rows'] as $values) $rows[]=['payload'=>$values,'issue_id'=>null,'version'=>null,'previous'=>null];
            } else {
                $values=$input['changes'];
                abort_if($this->validateRow($values,false)!==null,422);
                $query=WorkItemRead::query($scope);
                if (!empty($input['all_matching'])) {
                    $filters=$input['filters']??[];
                    abort_if(array_diff(array_keys($filters),['keyword','issue_search','state','priority','assignees','labels','module','cycle','due_from','due_to','hierarchy','order_by','per_page','type_ids','category_ids','version_ids','milestone_ids']),422);
                    $filterRequest=$request->duplicate(query:$filters,request:[]);
                    // A JSON POST's original body must not shadow GET filters used by the issue list.
                    $filterRequest->setJson(new \Symfony\Component\HttpFoundation\InputBag([]));
                    $filterRequest->setMethod('GET');
                    app(WorkItemController::class)->filter($filterRequest,$scope,$query);
                } else {
                    abort_if(empty($input['ids']),422);
                    $query->whereIn('i.id',array_unique($input['ids']));
                }
                $targets=$query->orderBy('i.id')->limit(10001)->get();
                abort_if($targets->count()>10000,422);
                foreach ($targets as $item) $rows[]=['payload'=>$values,'issue_id'=>$item->id,'version'=>$this->revision($item),
                    'previous'=>json_encode(array_intersect_key(WorkItemRead::resource($item,false),$values+['name'=>'']),JSON_THROW_ON_ERROR)];
            }
            $seen=[];$inserts=[];
            foreach($rows as $i=>$row){
                $errors=$this->validateRow($row['payload'],$create);
                $payload=$row['payload'];ksort($payload);
                $encoded=json_encode($payload,JSON_THROW_ON_ERROR);
                if($create && isset($seen[$encoded])) $errors='duplicate_row';
                $seen[$encoded]=true;
                $inserts[]=array_replace($row,['batch_id'=>$batch,'position'=>$i+1,'payload'=>$encoded,'fingerprint'=>hash('sha256',$encoded),'status'=>$errors?'failed':'ready','error'=>$errors]);
            }
            foreach(array_chunk($inserts,100) as $chunk) DB::table('backtask_batch_rows')->insert($chunk);
            return $this->report($batch);
        },3);
    }

    public function apply(Request $request): JsonResponse
    {
        $scope=$this->scope($request);
        $batch=DB::table('backtask_batches')->where('id',$request->route('batch'))->where('project_id',$scope->project->id)->where('actor_id',$scope->actor)->firstOrFail();
        $input=$request->validate(['corrections'=>'nullable|array|max:1000','corrections.*'=>'array','positions'=>'sometimes|array|max:10000','positions.*'=>'integer|min:1']);
        $rows=DB::table('backtask_batch_rows')->where('batch_id',$batch->id)->where('status','!=','applied');
        if(isset($input['positions']))$rows->whereIn('position',$input['positions']);
        foreach($rows->orderBy('position')->pluck('position') as $position) {
            DB::transaction(function() use($request,$batch,$position,$input):void{
                $scope=$this->scope($request,true);
                $query=DB::table('backtask_batch_rows')->where('batch_id',$batch->id)->where('position',$position);
                $row=(clone $query)->lockForUpdate()->firstOrFail();
                if($row->status==='applied')return;
                $corrected=$input['corrections'][$position]??null;
                if($row->status==='failed' && $corrected===null)return;
                $payload=$corrected??json_decode($row->payload,true,flags:JSON_THROW_ON_ERROR);
                ksort($payload);
                $encoded=json_encode($payload,JSON_THROW_ON_ERROR);
                $fingerprint=hash('sha256',$encoded);
                $error=$this->validateRow($payload,$batch->kind==='import');
                if ($batch->kind==='import' && DB::table('backtask_batch_rows')->where('batch_id',$batch->id)->where('fingerprint',$fingerprint)->where('status','applied')->exists()) $error='duplicate_row';
                if(!$error){
                    $route=clone $request->route();$route->setParameter('issue',$row->issue_id);
                    $write=clone $request;$write->setJson(new \Symfony\Component\HttpFoundation\InputBag($payload));
                    $write->setMethod($row->issue_id?'PATCH':'POST');$write->setRouteResolver(fn()=>$route);
                    $write->replace($payload);
                    if($row->issue_id){
                        $current=WorkItemRead::query($scope)->where('i.id',$row->issue_id)->first();
                        if(!$current || $this->revision($current)!==$row->version) $error='version_conflict';
                    }
                    if(!$error){
                        try{$saved=app(WorkItemWrite::class)->save($write);$query->update(['issue_id'=>$saved->id,'status'=>'applied','error'=>null,'payload'=>$encoded,'fingerprint'=>$fingerprint]);return;}
                        catch(HttpResponseException|HttpExceptionInterface|ValidationException $failure){$error='invalid_or_unavailable';}
                    }
                }
                $query->update(['status'=>'failed','error'=>$error,'payload'=>$encoded,'fingerprint'=>$fingerprint]);
            },3);
        }
        return $this->report($batch->id);
    }

    public function show(Request $request): JsonResponse
    {
        $scope=$this->scope($request);
        $batch=DB::table('backtask_batches')->where('id',$request->route('batch'))->where('project_id',$scope->project->id)->where('actor_id',$scope->actor)->firstOrFail();
        return $this->report($batch->id);
    }

    private function report(string $id): JsonResponse
    {
        $rows=DB::table('backtask_batch_rows')->where('batch_id',$id)->orderBy('position')->get(['position','payload','previous','issue_id','status','error']);
        foreach($rows as $row){
            $row->payload=json_decode($row->payload,true,flags:JSON_THROW_ON_ERROR);
            $row->previous=$row->previous===null?null:json_decode($row->previous,true,flags:JSON_THROW_ON_ERROR);
        }
        return response()->json(['id'=>$id,'rows'=>$rows]);
    }
}
