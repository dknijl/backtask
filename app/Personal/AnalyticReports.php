<?php

namespace App\Personal;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AnalyticReports
{
    public function report(Request $request): Response
    {
        $scope=WorkspaceData::current($request);
        if ($request->routeIs('analysis.overview')) return response()->json(ReportOverview::build($scope,$request->query()));
        abort_if($scope->workspace->role<15,403);
        $input=$request->all();
        if ($request->isMethod('POST')) {
            AnalyticPlot::axes($input);
            ReportFilters::apply($input);
            Queue::connection('database')->pushOn('domain',new MailAnalyticReport($scope->workspace->id,$scope->actor,$input,(string)Str::uuid()));
            $email=DB::table('users')->where('id',$scope->actor)->value('email');
            return response()->json(['message'=>'Once the export is ready it will be emailed to you at '.$email]);
        }
        if ($id=$request->route('report')) {
            $view=DB::table('analytic_views')->where('workspace_id',$scope->workspace->id)->where('id',$id)->whereNull('deleted_at')->firstOrFail();
            $input=json_decode($view->query_dict,true)??[];
            $input['segment']=$request->query('segment');
            $report=AnalyticPlot::build($scope,$input,json_decode($view->query,true)??[]);
            unset($report['extras']);
            return response()->json($report);
        }
        return response()->json(AnalyticPlot::build($scope,$input));
    }

    public function views(Request $request): Response
    {
        return DB::transaction(function() use($request){
            $scope=WorkspaceData::current($request,!$request->isMethodSafe());
            abort_if($scope->workspace->role<15,403);
            $rows=DB::table('analytic_views')->where('workspace_id',$scope->workspace->id)->whereNull('deleted_at');
            $id=$request->route('report');
            $resource=static fn(object $row)=>WorkspaceData::resource($row,['query','query_dict'],['workspace','created_by','updated_by']);
            if($request->isMethodSafe()){
                if ($id)return response()->json($resource($rows->where('id',$id)->firstOrFail()));
                return response()->json($rows->orderByDesc('created_at')->orderBy('id')->get()->map($resource));
            }
            if ($id) {
                $rows->where('id',$id);
                (clone $rows)->lockForUpdate()->firstOrFail();
            }
            $data=['updated_at'=>now(),'updated_by_id'=>$scope->actor];
            if ($request->isMethod('DELETE')) {
                $rows->update($data+['deleted_at'=>now()]);
                return response()->noContent();
            }
            $values=$request->validate(['name'=>($id?'sometimes|':'').'required|string|max:255','description'=>'sometimes|nullable|string','query_dict'=>'sometimes|array']);
            $data+=array_intersect_key($values,array_flip(['name','description']));
            if (array_key_exists('description',$data))$data['description']??='';
            if (!$id||array_key_exists('query_dict',$values)) {
                $params=$values['query_dict']??[];
                $data['query_dict']=json_encode((object)$params,JSON_THROW_ON_ERROR);
                $data['query']=json_encode((object)ReportFilters::apply($params),JSON_THROW_ON_ERROR);
            }
            if ($id)$rows->update($data);
            else{
                $id=(string)Str::uuid();
                $rows->insert($data+['id'=>$id,'workspace_id'=>$scope->workspace->id,'description'=>'','created_at'=>now(),'created_by_id'=>$scope->actor]);
            }
            return response()->json($resource($rows->where('id',$id)->firstOrFail()),$request->isMethod('POST')?201:200);
        });
    }
}
