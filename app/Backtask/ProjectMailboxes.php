<?php

namespace App\Backtask;

use App\WorkItems\ProjectAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class ProjectMailboxes
{
    public static function admin(Request $request): ProjectAccess
    {
        $access = ProjectAttributes::access($request,!$request->isMethodSafe());
        abort_unless($access->project->role === 20 || $access->project->workspace_role === 20,403);
        return $access;
    }

    public static function writers(string $project)
    {
        return DB::table('project_members as pm')->join('workspace_members as wm',function ($join) {
            $join->on('wm.member_id','=','pm.member_id')->on('wm.workspace_id','=','pm.workspace_id');
        })->join('users as u','u.id','=','pm.member_id')->where('pm.project_id',$project)
            ->whereIn('pm.role',[15,20])->whereIn('wm.role',[15,20])->where('wm.is_active',true)->where('pm.is_active',true)
            ->where('u.is_active',true)->whereNull('wm.deleted_at')->whereNull('pm.deleted_at');
    }

    private static function address(): string
    {
        return 'issues+'.bin2hex(random_bytes(18)).'@plane.local';
    }

    private static function resource(object $box): array
    {
        return ['id'=>$box->id,'name'=>$box->name,'address'=>$box->address,'enabled'=>(bool)$box->enabled,'senders'=>json_decode($box->senders)];
    }

    public function index(Request $request): Response
    {
        $project=self::admin($request)->project->id;
        return response()->json(['items'=>DB::table('backtask_mailboxes')->where('project_id',$project)->whereNull('deleted_at')
            ->orderBy('name')->get()->map(self::resource(...)), 'port'=>env('PLANE_INBOUND_SMTP_PORT')?(int)env('PLANE_INBOUND_SMTP_PORT'):null, 'writers'=>self::writers($project)->orderBy('u.email')->get(['u.id','u.email'])],
            headers:['Cache-Control'=>'private, no-store']);
    }

    public function history(Request $request): Response
    {
        $box=DB::table('backtask_mailboxes')->where('project_id',self::admin($request)->project->id)->where('id',$request->route('id'))->firstOrFail();
        return response()->json(DB::table('backtask_inbound_mail_logs')->where('mailbox_id',$box->id)
            ->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get(['id','created_at','outcome','issue_id','actor_id']));
    }

    public function rotate(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $query=DB::table('backtask_mailboxes')->where('project_id',self::admin($request)->project->id)->whereNull('deleted_at')->where('id',$request->route('id'));
            (clone $query)->lockForUpdate()->firstOrFail();
            $query->update(['address'=>self::address()]);
            return response()->json(self::resource($query->first()),headers:['Cache-Control'=>'private, no-store']);
        });
    }

    public function save(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $project=self::admin($request)->project->id;
            $id=$request->route('id');
            $rows=DB::table('backtask_mailboxes')->where('project_id',$project)->whereNull('deleted_at');
            if ($id) {
                $rows->where('id',$id);
                (clone $rows)->lockForUpdate()->firstOrFail();
                if ($request->isMethod('DELETE')) {
                    $rows->update(['enabled'=>false,'deleted_at'=>now()]);
                    return response()->noContent();
                }
            }
            $required=$id?'sometimes|required':'required';
            $data=$request->validate(['name'=>$required.'|string|max:120','senders'=>$required.'|array|list|min:1|max:100',
                'senders.*'=>'required|uuid|distinct','enabled'=>'sometimes|boolean']);
            if (isset($data['senders'])) {
                abort_unless(self::writers($project)->whereIn('u.id',$data['senders'])->count()===count($data['senders']),422);
                $data['senders']=json_encode($data['senders'], JSON_THROW_ON_ERROR);
            }
            if ($id) {
                if ($data) $rows->update($data);
            } else {
                $id=(string)Str::uuid();
                $rows->insert($data+['id'=>$id,'project_id'=>$project,'address'=>self::address(),'enabled'=>true]);
            }
            return response()->json(self::resource($rows->where('id',$id)->firstOrFail()),$request->isMethod('POST')?201:200,['Cache-Control'=>'private, no-store']);
        });
    }
}
