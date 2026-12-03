<?php
namespace App\Pages;

use App\Auth\MemberSession;
use App\Collaboration\DocumentAccess;
use App\WorkItems\ProjectAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PageEndpoints
{
    public function summary(Request $request):JsonResponse
    {
        $access=ProjectAccess::resolve($request);
        $row=ProjectPages::visible($access)->whereNull('p.parent_id')->select([])
            ->selectRaw('count(case when p.access=0 and p.archived_at is null then 1 end) as public_pages')
            ->selectRaw('count(case when p.access!=0 and p.archived_at is null then 1 end) as private_pages')
            ->selectRaw('count(p.archived_at) as archived_pages')->first();
        return response()->json($row);
    }

    public function favorite(Request $request):Response
    {
        return DB::transaction(function() use($request){
            $access=ProjectAccess::resolve($request,true);
            abort_unless($access->project->role>=15,403);
            $page=ProjectPages::one($access,$request->route('page'),true);
            $key=['workspace_id'=>$access->project->workspace_id,'project_id'=>$access->project->id,'entity_type'=>'page','entity_identifier'=>$page->id,'user_id'=>$access->actor];
            $rows=DB::table('user_favorites')->where($key)->whereNull('deleted_at');
            if($request->isMethod('DELETE'))$rows->delete();
            elseif(!$rows->exists()){
                $max=DB::table('user_favorites')->where('user_id',$access->actor)->where('workspace_id',$access->project->workspace_id)->whereNull('deleted_at')->max('sequence');
                DB::table('user_favorites')->insert($key+['id'=>(string)Str::uuid(),'sequence'=>$max===null?65535:$max+10000,'is_folder'=>false,
                    'created_at'=>now(),'updated_at'=>now(),'created_by_id'=>$access->actor,'updated_by_id'=>$access->actor]);
            }
            return response()->noContent();
        },3);
    }

    public function live(Request $request, MemberSession $session):JsonResponse
    {
        $user=$session->user()??abort(401);$action=$request->query('action');
        if(!in_array($action,['view','edit'],true))return response()->json(['error'=>'action must be view or edit'],400);
        try{
            $page=DocumentAccess::fromRequest($request,$user->id,$request->route('page'))->page(false,false);
            $memberReadOnly=min($page->workspace_role,$page->role)<=5 && $page->owned_by_id!==$user->id;
            if($action==='edit' && $memberReadOnly)abort(404);
            return response()->json(['project_id'=>$page->project_id]+($action==='view'?['read_only'=>$memberReadOnly]:[]));
        } catch(\DomainException){return response()->json(['error'=>'Page not found'],404);}
    }
}
