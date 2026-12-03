<?php

namespace App\Personal;

use App\Auth\MemberSession;
use App\WorkItems\ProjectAccess;
use App\WorkItems\ProjectCollection;
use App\Workspaces\ExternalMember;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class ActivityReports
{
    private function visible(string $viewer): Builder
    {
        return DB::table('issue_activities as a')->join('issues as i',fn($j)=>$j->on('i.id','=','a.issue_id')->on('i.project_id','=','a.project_id')->on('i.workspace_id','=','a.workspace_id'))
            ->join('projects as p','p.id','=','i.project_id')->join('workspaces as w','w.id','=','i.workspace_id')
            ->join('project_members as pm',fn($j)=>$j->on('pm.project_id','=','i.project_id')->on('pm.workspace_id','=','i.workspace_id'))
            ->join('workspace_members as wm',fn($j)=>$j->on('wm.workspace_id','=','i.workspace_id')->on('wm.member_id','=','pm.member_id'))
            ->join('states as s','s.id','=','i.state_id')->where('s.group','!=','triage')->where('pm.member_id',$viewer)
            ->whereNull('a.deleted_at')->whereNull('i.deleted_at')->whereNull('p.deleted_at')->whereNull('w.deleted_at')->whereNull('i.archived_at')->whereNull('p.archived_at')
            ->where('i.is_draft',false)->where('pm.is_active',true)->where('wm.is_active',true)->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')
            ->where(fn($q)=>$q->where('i.created_by_id',$viewer)->orWhere('p.guest_view_all_features',true)->orWhere(fn($q)=>$q->where('pm.role','>=',15)->where('wm.role','>=',15)))
            ->select('a.*','i.name as issue_name','i.sequence_id','p.name as project_name','p.identifier','w.name as workspace_name','w.slug');
    }

    public function mine(Request $request): Response
    {
        $actor=app(MemberSession::class)->user()??abort(401);
        $q=$this->visible($actor->id)->where('a.actor_id',$actor->id);
        $order=$request->query('order_by','-created_at');
        if(!in_array($order,['created_at','-created_at','updated_at','-updated_at','id','-id','verb','-verb','field','-field'],true))$order='-created_at';
        $q->orderBy('a.'.ltrim($order,'-'),str_starts_with($order,'-')?'desc':'asc')->orderBy('a.id');
        return ProjectCollection::page($request,$q,function($row)use($actor){
            $detail=['actor_detail'=>ExternalMember::user($actor,false),
                'issue_detail'=>['id'=>$row->issue_id,'name'=>$row->issue_name,'sequence_id'=>$row->sequence_id,'project_id'=>$row->project_id],
                'project_detail'=>['id'=>$row->project_id,'name'=>$row->project_name,'identifier'=>$row->identifier],
                'workspace_detail'=>['id'=>$row->workspace_id,'name'=>$row->workspace_name,'slug'=>$row->slug],'source_data'=>null];
            unset($row->issue_name,$row->sequence_id,$row->project_name,$row->identifier,$row->workspace_name,$row->slug);
            if(in_array($row->field,['parent','parent_id','sub_issue','relation','relations','comment'],true)) {
                $row->old_value=$row->new_value=$row->old_identifier=$row->new_identifier=null;
            }
            return $detail+WorkspaceData::resource($row,[],['actor','workspace','project','issue','created_by','updated_by']);
        });
    }

    public function download(Request $request): Response
    {
        $scope=WorkspaceData::current($request);
        abort_if($scope->workspace->role<15,403);
        if(!$request->filled('date'))ProjectAccess::reject(['error'=>'Date is required'],400);
        $day=$request->validate(['date'=>'required|date_format:Y-m-d'])['date'];
        $q=$this->visible($scope->actor)->join('users as actor','actor.id','=','a.actor_id')->where('a.workspace_id',$scope->workspace->id)
            ->where('a.actor_id',$request->route('person'))->whereDate('a.created_at',$day)->where(fn($q)=>$q->whereNull('a.field')->orWhereNotIn('a.field',['comment','vote','reaction','draft']))
            ->addSelect('actor.display_name')->orderByDesc('a.created_at')->orderBy('a.id')->limit(10000);
        return response()->streamDownload(function()use($q){
            $file=fopen('php://output','w');
            fputcsv($file,['Actor name','Issue ID','Project','Created at','Updated at','Action','Field','Old value','New value'],',','"','',"\r\n");
            foreach($q->cursor() as $r){
                $hide=in_array($r->field,['parent','parent_id','sub_issue','relation','relations'],true);
                $row=[$r->display_name,$r->identifier.' - '.$r->sequence_id,$r->project_name,$r->created_at,$r->updated_at,$r->verb,$r->field,
                    $hide?'':$r->old_value,$hide?'':$r->new_value];
                fputcsv($file,array_map(fn($v)=>is_string($v)&&preg_match('/^(?:[\t\r\n]|\s*[=+@-])/u',$v)?"'".$v:$v,$row),',','"','',"\r\n");
            }
            fclose($file);
        },'workspace-user-activity.csv',['Content-Type'=>'text/csv','Cache-Control'=>'private, no-store']);
    }
}
