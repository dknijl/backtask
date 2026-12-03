<?php

namespace App\Http;

use App\Auth\MemberSession;
use App\Instance\Settings;
use App\Workspaces\Projects;
use App\Workspaces\Workspaces;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class PersonalInvitationsController
{
    public function workspaces(Request $request, MemberSession $session): Response
    {
        return DB::transaction(function () use ($request, $session) {
            $read = $request->isMethodSafe();
            $user = $read ? $session->user() : $session->lockedUser();
            abort_unless($user, 401);
            $emailClaim = $user->is_email_verified || !Settings::read(['EMAIL_HOST' => config('instance.flags.EMAIL_HOST')])['EMAIL_HOST'];
            if (!$emailClaim) {
                abort_unless($read, 403);
                return response()->json([]);
            }
            $rows = DB::table('workspace_member_invites as i')->join('workspaces as w', 'w.id', '=', 'i.workspace_id')
                ->whereRaw('lower(i.email) = ?', [mb_strtolower($user->email)])->whereNull('i.deleted_at')->whereNull('i.responded_at')->whereNull('w.deleted_at');
            \App\Workspaces\InvitationLifetime::active($rows,'i');
            $map = static fn ($r) => ['id' => $r->id, 'role' => $r->role, 'email' => $r->email, 'workspace' => ['id' => $r->workspace_id,'name' => $r->name,'slug' => $r->slug]];
            $rows->select('i.id','i.email','i.role','i.workspace_id','w.slug','w.name');
            if ($read) {
                return response()->json($rows->orderByDesc('i.created_at')->get()->map($map), headers:['Cache-Control'=>'private, no-store']);
            }
            $ids = $request->validate(['invitations'=>'required|array|list|max:100','invitations.*'=>'required|uuid|distinct'])['invitations'];
            $invites = $rows->whereIn('i.id',$ids)->orderBy('i.workspace_id')->lockForUpdate()->get();
            abort_unless($invites->count() === count($ids), 404);
            foreach ($invites as $invite) {
                $members = DB::table('workspace_members')->where('workspace_id',$invite->workspace_id)->where('member_id',$user->id)->whereNull('deleted_at');
                $existing = (clone $members)->lockForUpdate()->first();
                abort_unless(in_array((int) $invite->role,[5,15,20],true),400);
                if (!$existing) {
                    Workspaces::addMember($invite->workspace_id,$user->id,$invite->role,$user->id);
                } elseif (!$existing->is_active) {
                    $members->update(['role'=>$invite->role,'is_active'=>true,'updated_at'=>now(),'updated_by_id'=>$user->id]);
                }
                DB::table('workspace_member_invites')->where('id',$invite->id)->update(['accepted'=>true,'responded_at'=>now(),'deleted_at'=>now(),'updated_at'=>now(),'updated_by_id'=>$user->id]);
            }
            return response()->json(['message'=>'Workspace invitations accepted']);
        },3);
    }

    public function project(Request $request, MemberSession $session): Response
    {
        return DB::transaction(function () use ($request,$session) {
            $read = $request->isMethodSafe();
            $user = $read ? null : $session->lockedUser();
            $rows = DB::table('project_member_invites as i')->join('projects as p', fn ($join) => $join->on('p.id','=','i.project_id')->on('p.workspace_id','=','i.workspace_id'))
                ->join('workspaces as w','w.id','=','i.workspace_id')->where('w.slug',$request->route('slug'))->where('p.id',$request->route('project'))
                ->where('i.id',$request->route('invite'))->whereNull('i.deleted_at')->whereNull('w.deleted_at')->whereNull('p.deleted_at')->whereNull('p.archived_at');
            $row = ($read ? $rows : $rows->lockForUpdate())->firstOrFail(['i.*','p.name']);
            \App\Workspaces\InvitationLifetime::requireActive($row);
            if ($read) {
                return response()->json(['id'=>$row->id,'project'=>['id'=>$row->project_id,'name'=>$row->name],'responded_at'=>$row->responded_at], headers:['Cache-Control'=>'no-store']);
            }
            $token = $request->input('token');
            abort_unless(is_string($token) && $token !== '' && hash_equals($row->token,$token),403);
            abort_unless($user,401);
            abort_unless(strcasecmp($row->email,$user->email)===0,403);
            abort_if($row->responded_at !== null,400);
            $accepted = $request->input('accepted');
            abort_unless(is_bool($accepted) && in_array((int) $row->role,[5,15,20],true),400);
            if ($accepted) {
                $existing = DB::table('workspace_members')->where('workspace_id',$row->workspace_id)->where('member_id',$user->id)->whereNull('deleted_at')->lockForUpdate()->first();
                if (!$existing) {
                    Workspaces::addMember($row->workspace_id,$user->id,min(15,$row->role),$user->id);
                } elseif (!$existing->is_active) {
                    DB::table('workspace_members')->where('id',$existing->id)->update(['is_active'=>true,'updated_at'=>now(),'updated_by_id'=>$user->id]);
                }
                $pm = DB::table('project_members')->where('workspace_id',$row->workspace_id)->where('project_id',$row->project_id)->where('member_id',$user->id)->whereNull('deleted_at')->lockForUpdate()->first();
                if (!$pm) {
                    Projects::addMember($row->workspace_id,$row->project_id,$user->id,$row->role,$user->id);
                } else {
                    \App\Backtask\TeamMembership::keepDirect($pm->id);
                    if (!$pm->is_active) DB::table('project_members')->where('id',$pm->id)->update(['is_active'=>true,'role'=>$row->role,'updated_at'=>now(),'updated_by_id'=>$user->id]);
                }
            }
            DB::table('project_member_invites')->where('id',$row->id)->update(['responded_at'=>now(),'accepted'=>$accepted,'updated_at'=>now(),'updated_by_id'=>$user->id]);
            return response()->json(['message'=>$accepted ? 'Project Invitation Accepted' : 'Project Invitation was not accepted']);
        },3);
    }
}
