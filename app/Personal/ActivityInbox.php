<?php

namespace App\Personal;

use App\Mail\IssueDigest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ActivityInbox
{
    /** Persist activity and its recipient records in the caller's mutation transaction. */
    public static function record(array $activity, array $notify = [], array $mentioned = [], bool $subscribeActor = true): void
    {
        DB::table('issue_activities')->insert($activity);
        $field = $activity['field'] ?? null;
        if (in_array($field,['description','description_html'],true)) {
            return;
        }
        $issue = DB::table('issues as i')->join('projects as p','p.id','=','i.project_id')
            ->join('workspaces as w','w.id','=','i.workspace_id')->join('states as s','s.id','=','i.state_id')
            ->where('i.id',$activity['issue_id'])->where('i.project_id',$activity['project_id'])->where('i.workspace_id',$activity['workspace_id'])
            ->whereNull('i.deleted_at')->whereNull('i.archived_at')->where('i.is_draft',false)->where('s.group','!=','triage')
            ->whereNull('p.archived_at')->whereNull('p.deleted_at')->whereNull('w.deleted_at')
            ->first(['i.id','i.name','i.created_by_id','i.sequence_id','i.project_id','p.identifier','p.guest_view_all_features','w.slug as workspace_slug','s.name as state_name','s.group as state_group']);
        if (!$issue) {
            return;
        }
        $scope = ['issue_id'=>$issue->id,'project_id'=>$issue->project_id,'workspace_id'=>$activity['workspace_id']];
        $members = DB::table('project_members as pm')->join('workspace_members as wm',fn ($j) => $j->on('wm.workspace_id','=','pm.workspace_id')->on('wm.member_id','=','pm.member_id'))
            ->join('users as u','u.id','=','pm.member_id')->where('pm.project_id',$scope['project_id'])->where('pm.workspace_id',$scope['workspace_id'])
            ->where('pm.is_active',true)->where('wm.is_active',true)->whereNull('pm.deleted_at')->whereNull('wm.deleted_at')
            ->whereIn('pm.role',[5,15,20])->whereIn('wm.role',[5,15,20])->where('u.is_active',true)->where('u.is_bot',false);
        if (!$issue->guest_view_all_features) {
            $members->where(fn ($q) => $q->where('pm.member_id',$issue->created_by_id)
                ->orWhere(fn ($q) => $q->where('wm.role','>=',15)->where('pm.role','>=',15)));
        }
        $actor = $activity['actor_id'];
        $subscribe = $subscribeActor ? [$actor] : [];
        if ($field === 'assignees' && !empty($activity['new_identifier'])) {
            $subscribe[] = $activity['new_identifier'];
        }
        $now = $activity['created_at'];
        foreach ((clone $members)->whereIn('pm.member_id',$subscribe)->pluck('pm.member_id') as $id) {
            DB::table('issue_subscribers')->insertOrIgnore($scope+['id'=>(string) Str::uuid(),'subscriber_id'=>$id,
                'created_at'=>$now,'updated_at'=>$now,'created_by_id'=>$id,'updated_by_id'=>$id]);
        }
        $notify=array_values(array_diff(array_unique([...$notify, ...$mentioned]),[$actor]));
        if ($notify && (clone $members)->whereIn('pm.member_id',$notify)->distinct()->count('pm.member_id')!==count($notify)){
            \App\WorkItems\ProjectAccess::reject(['notify_ids'=>['Choose members who can read this work item.']],400);
        }
        $recipients = $members->where('pm.member_id','!=',$actor)->where(fn($q)=>$q->whereIn('pm.member_id',
            DB::table('issue_subscribers')->where($scope)->whereNull('deleted_at')->select('subscriber_id'))->orWhereIn('pm.member_id',$notify))->distinct()->pluck('pm.member_id');
        if ($recipients->isEmpty()) {
            return;
        }
        $assignees = DB::table('issue_assignees')->where($scope)->whereNull('deleted_at')->pluck('assignee_id');
        $prefs = DB::table('user_notification_preferences')->whereNull('workspace_id')->whereNull('project_id')->whereNull('deleted_at')
            ->whereIn('user_id',$recipients)->get()->keyBy('user_id');
        $payload = ['issue'=>array_diff_key((array)$issue,['created_by_id'=>true,'guest_view_all_features'=>true]),
            'issue_activity'=>['id'=>$activity['id'],'verb'=>$activity['verb'],'field'=>$field,'actor'=>$actor,
                'old_value'=>$activity['old_value'] ?? '', 'new_value'=>$activity['new_value'] ?? '',
                'old_identifier'=>$activity['old_identifier'] ?? null,'new_identifier'=>$activity['new_identifier'] ?? null,
                'issue_comment'=>$field === 'comment' ? trim(strip_tags($activity['new_value'] ?? '')) : '',
                'activity_time'=>$now->toIso8601String()]];
        // Notification snapshots can outlive the recipient's access to the other work item.
        if (in_array($field, ['parent', 'parent_id', 'sub_issue', 'relation', 'relations'], true)) {
            foreach (['old_value', 'new_value', 'old_identifier', 'new_identifier'] as $sensitive) {
                $payload['issue_activity'][$sensitive] = null;
            }
        }
        $common = ['entity_identifier'=>$issue->id,'entity_name'=>'issue','triggered_by_id'=>$actor,
            'data'=>json_encode($payload,JSON_THROW_ON_ERROR),'created_at'=>$now,'updated_at'=>$now];
        foreach ($recipients as $id) {
            $mention = in_array($id, $mentioned, true);
            if ($mention) {
                DB::table('issue_mentions')->insertOrIgnore($scope + ['id'=>(string) Str::uuid(),'mention_id'=>$id,
                    'created_at'=>$now,'updated_at'=>$now,'created_by_id'=>$actor,'updated_by_id'=>$actor]);
            }
            $group = match (true) {
                $mention => 'mentioned', $issue->created_by_id === $id => 'created', $assignees->contains($id) => 'assigned', default => 'subscribed',
            };
            DB::table('notifications')->insert($common+['id'=>(string) Str::uuid(),'receiver_id'=>$id,'workspace_id'=>$scope['workspace_id'],'project_id'=>$scope['project_id'],
                'sender'=>'in_app:issue_activities:'.$group,'title'=>$activity['comment'],'message_html'=>'','message_stripped'=>$issue->name]);
            if ($preference=$prefs->get($id)) {
                if (IssueDigest::enabled($preference,$mention ? 'mention' : ($field ?? 'created'),$payload['issue_activity'],$scope['project_id'])) {
                    DB::table('email_notification_logs')->insert($common+['id'=>(string) Str::uuid(),'entity'=>'issue','receiver_id'=>$id]);
                }
            }
        }
    }
}
