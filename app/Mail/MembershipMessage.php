<?php

namespace App\Mail;

use Illuminate\Support\Facades\DB;

/** Resolve a committed event against its original workspace immediately before delivery. */
final class MembershipMessage
{
    public static function resolve(object $receipt): ?array
    {
        $addition = $receipt->kind === 'project_addition';
        $table = match ($receipt->kind) {
            'workspace_invite' => 'workspace_member_invites',
            'project_invite' => 'project_member_invites',
            'project_addition' => 'project_members',
        };
        $query = DB::table($table.' as m')->join('workspaces as w', 'w.id', '=', 'm.workspace_id')
            ->where('m.id', $receipt->object_id)->where('m.workspace_id', $receipt->workspace_id)
            ->whereNull('m.deleted_at')->whereNull('w.deleted_at')
            ->select(['w.slug', 'w.name as workspace_name']);
        if ($receipt->kind !== 'workspace_invite') {
            $query->join('projects as p', function ($join) {
                $join->on('p.id', '=', 'm.project_id')->on('p.workspace_id', '=', 'm.workspace_id');
            })->whereNull('p.deleted_at')->addSelect('p.name as project_name', 'p.id as project_id');
        }
        if ($addition) {
            $query->join('users as u', 'u.id', '=', 'm.member_id')
                ->join('workspace_members as wm', function ($join) {
                    $join->on('wm.member_id', '=', 'm.member_id')->on('wm.workspace_id', '=', 'm.workspace_id');
                })->where('wm.is_active', true)->whereNull('wm.deleted_at')
                ->where('u.is_active', true)->where('m.is_active', true)->addSelect('u.email');
        } else {
            \App\Workspaces\InvitationLifetime::active($query,'m');
            $query->where('m.created_by_id', $receipt->actor_id)->where('m.accepted', false)
                ->whereNull('m.responded_at')->addSelect('m.email', 'm.token');
        }
        $row = $query->first();
        $actor = DB::table('users')->where('id', $receipt->actor_id)->first(['first_name', 'display_name', 'email']);
        if (!$row || !$actor) {
            return null;
        }
        $from = $actor->first_name ?: ($actor->display_name ?: $actor->email);
        $origin = rtrim(config('membership_mail.origin'), '/');
        if ($addition) {
            $subject = 'You have been invited to a Backtask project';
            $label = $from.' added you to '.$row->project_name.' in '.$row->workspace_name.'.';
            $url = $origin.'/'.rawurlencode($row->slug).'/projects/'.$row->project_id.'/issues';
        } else {
            $workspace = $receipt->kind === 'workspace_invite';
            $name = $workspace ? $row->workspace_name : $row->project_name;
            $subject = $from.($workspace ? ' has invited you to join them in ' : ' invited you to join ').$name.' on Backtask';
            $label = $subject.'.';
            $params = ['invitation_id' => $receipt->object_id, 'slug' => $row->slug];
            if (!$workspace) {
                $params['project_id'] = $row->project_id;
            }
            $url = $origin.($workspace ? '/workspace-invitations/' : '/project-invitations/')
                .'?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986).'#token='.rawurlencode($row->token);
        }
        return ['to' => $row->email, 'subject' => $subject, 'label' => $label, 'url' => $url,
            'invite_table' => $addition ? null : $table];
    }

    /** Commit confirmed delivery and its proof-free invitation history in the caller's transaction. */
    public static function recordDelivery(object $receipt, ?array $message): void
    {
        if ($message && $message['invite_table']) {
            DB::table($message['invite_table'])->where('id', $receipt->object_id)
                ->where('workspace_id', $receipt->workspace_id)->update(['message' => $message['label']]);
        }
        DB::table('laravel_membership_deliveries')->where('id', $receipt->id)->where('state', 'sending')
            ->update(['state' => 'sent', 'sent_at' => now()]);
    }
}
