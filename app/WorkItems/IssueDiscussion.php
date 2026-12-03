<?php

namespace App\WorkItems;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueDiscussion
{
    public function subscribe(Request $request): JsonResponse|Response
    {
        return $this->subscriptions($request, roster: false);
    }

    public function subscribers(Request $request): JsonResponse|Response
    {
        return $this->subscriptions($request, roster: true);
    }

    private function subscriptions(Request $request, bool $roster): JsonResponse|Response
    {
        return DB::transaction(function () use ($request, $roster) {
            $read = $request->isMethod('GET');
            $access = ProjectAccess::resolve($request, !$read);
            $issue = WorkItemRead::one($access, 'id', $request->route('issue'));
            $project = $access->project;
            $scope = ['issue_id' => $issue->id, 'workspace_id' => $project->workspace_id, 'project_id' => $project->id];
            $rows = DB::table('issue_subscribers')->where($scope)->whereNull('deleted_at');
            $subscriber = $access->actor;
            if ($roster) {
                $members = DB::table('project_members as pm')->join('workspace_members as wm',fn ($q) => $q
                    ->on('wm.workspace_id','=','pm.workspace_id')->on('wm.member_id','=','pm.member_id'))
                    ->join('users as u','u.id','=','pm.member_id')->where('pm.workspace_id',$scope['workspace_id'])
                    ->where('pm.project_id',$scope['project_id'])->where('wm.is_active',true)->whereNull('wm.deleted_at')
                    ->where('pm.is_active',true)->whereNull('pm.deleted_at')->where('u.is_active',true)->where('u.is_bot',false);
                if ($read) {
                    $candidates = $members->select('pm.id','u.id as user_id','u.first_name','u.last_name','u.display_name','u.avatar','u.avatar_asset_id')
                        ->selectSub((clone $rows)->whereColumn('subscriber_id','u.id')->selectRaw('count(*)'),'is_subscribed')
                        ->orderBy('u.display_name')->orderBy('pm.id')->get();
                    return response()->json($candidates->map(static fn ($member) => ['id' => $member->id,
                        'is_subscribed' => (bool) $member->is_subscribed, 'member' => ['id' => $member->user_id,
                            'first_name' => $member->first_name, 'last_name' => $member->last_name, 'display_name' => $member->display_name,
                            'avatar' => $member->avatar, 'avatar_url' => $member->avatar_asset_id ? '/api/assets/v2/static/'.$member->avatar_asset_id.'/' : ($member->avatar ?: null),
                            'is_bot' => false]]), headers: ['Cache-Control' => 'private, no-store']);
                }
                if ($project->role < 15) {
                    ProjectAccess::denied();
                }
                $subscriber = $request->route('subscriber') ?? $request->input('subscriber');
                if (!is_string($subscriber) || !Str::isUuid($subscriber)) {
                    ProjectAccess::reject(['subscriber' => ['Choose a project member.']], 400);
                }
                if (!$request->isMethod('DELETE')) {
                    $target = $members->where('u.id',$subscriber)->first(['pm.role','wm.role as workspace_role']);
                    if (!$target || (min((int) $target->role,(int) $target->workspace_role) === 5
                        && !$project->guest_view_all_features && $issue->created_by_id !== $subscriber)) {
                        ProjectAccess::reject(['subscriber' => ['Choose a member who can view this work item.']], 400);
                    }
                }
            }
            $rows->where('subscriber_id', $subscriber);
            if ($read) {
                return response()->json(['subscribed' => $rows->exists()], headers: ['Cache-Control' => 'private, no-store']);
            }
            $now = now()->utc();
            $stamp = $now->format('Y-m-d H:i:s.u');
            if ($request->isMethod('DELETE')) {
                abort_unless($rows->update(['updated_at' => $stamp, 'updated_by_id' => $access->actor, 'deleted_at' => $stamp]), 404);
                return response()->noContent();
            }
            if ($rows->exists()) {
                ProjectAccess::reject(['message' => 'User already subscribed to the issue.'], 400);
            }
            $id = (string) Str::uuid();
            DB::table('issue_subscribers')->insert($scope + ['id' => $id,'subscriber_id' => $subscriber,'created_at' => $stamp,'updated_at' => $stamp,
                'created_by_id' => $access->actor,'updated_by_id' => $access->actor]);
            return response()->json(['id' => $id,'issue' => $issue->id,'workspace' => $scope['workspace_id'],'project' => $scope['project_id'],
                'subscriber' => $subscriber,'created_at' => $now->toISOString(),'updated_at' => $now->toISOString(),'deleted_at'=>null,
                'created_by' => $access->actor,'updated_by' => $access->actor],201);
        }, 3);
    }

    public function history(Request $request, IssueComments $comments): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $limited = (int) $access->project->role === 5 && !$access->project->guest_view_all_features;
        $project = $access->project;
        $issue = WorkItemRead::conversationIssue($access, $request->route('issue'), includeArchived: true);
        $since = $request->query('created_at__gt');
        if ($since !== null) {
            abort_unless(is_string($since) && strtotime($since) !== false, 400);
            $since = CarbonImmutable::parse($since)->utc()->format('Y-m-d H:i:s.u');
        }
        $type = $request->query('activity_type');
        $rows = [];
        if ($type !== 'issue-property') {
            $rows = $comments->history(CommentThread::forProject($access, $issue->id), $since);
        }
        if ($type !== 'issue-comment') {
            $activity = $this->activities($access, $issue->id)->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
                ->when($since, fn ($q) => $q->where('a.created_at', '>', $since))->orderBy('a.created_at')->orderBy('a.id')
                ->get(['a.*', 'u.display_name', 'u.first_name', 'u.last_name']);
            foreach ($activity as $entry) {
                $row = $this->activityResource($entry, $limited);
                $row['actor_detail'] = $entry->actor_id ? ['id' => $entry->actor_id, 'display_name' => $entry->display_name,
                    'first_name' => $entry->first_name, 'last_name' => $entry->last_name] : null;
                $row['issue_detail'] = $issue;
                $row['project_detail'] = ['id' => $project->id, 'identifier' => $project->identifier, 'name' => $project->name];
                unset($row['display_name'], $row['first_name'], $row['last_name']);
                $rows[] = $row;
            }
        }
        foreach ($rows as &$row) {
            foreach (['created_at', 'updated_at'] as $field) {
                $row[$field] = CarbonImmutable::parse($row[$field])->utc()->format('Y-m-d\TH:i:s.u\Z');
            }
        }
        unset($row);
        usort($rows, fn ($a, $b) => [$a['created_at'], $a['id']] <=> [$b['created_at'], $b['id']]);
        return response()->json($rows, headers: ['Cache-Control' => 'private, no-store']);
    }
    private function activities(ProjectAccess $access, string $issue): \Illuminate\Database\Query\Builder
    {
        return DB::table('issue_activities as a')->where('a.issue_id', $issue)->where('a.project_id', $access->project->id)
            ->where('a.workspace_id', $access->project->workspace_id)->whereNull('a.deleted_at')
            ->where(fn ($rows) => $rows->whereNull('a.field')->orWhereNotIn('a.field', ['comment','vote','reaction','draft']));
    }

    private function activityResource(object $entry, bool $limited): array
    {
        $row = (array) $entry;
        foreach (['actor', 'workspace', 'project', 'issue', 'issue_comment', 'created_by', 'updated_by'] as $field) {
            $row[$field] = $row[$field.'_id'];
            unset($row[$field.'_id']);
        }
        $row['attachments'] = json_decode($row['attachments'], true) ?? [];
        if ($limited && in_array($entry->field, ['parent', 'relation', 'relations', 'sub_issue', 'parent_id'], true)) {
            $row['new_identifier'] = $row['old_identifier'] = $row['new_value'] = $row['old_value'] = null;
            $row['comment'] = '';
        }
        return $row;
    }

    public function externalActivities(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $issue = WorkItemRead::conversationIssue($access, $request->route('issue'), includeArchived: true);
        $rows = $this->activities($access, $issue->id);
        $limited = (int) $access->project->role === 5 && !$access->project->guest_view_all_features;
        $render = new ProjectResourceProjection($access, $request, function ($entry) use ($limited) {
            $row = $this->activityResource($entry, $limited);
            unset($row['created_by'], $row['updated_by']);
            foreach (['created_at','updated_at'] as $key) {
                $row[$key] = CarbonImmutable::parse($row[$key])->utc()->format('Y-m-d\TH:i:s.u\Z');
            }
            return $row;
        });
        if ($id = $request->route('activity')) {
            $row = $rows->where('a.id', $id)->first();
            return $row ? response()->json($render($row)) : response()->json(['message'=>'Activity not found.','code'=>'NOT_FOUND'], 404);
        }
        $order = $request->query('order_by');
        $order = in_array($order, ['created_at','-created_at','updated_at','-updated_at'], true) ? $order : 'created_at';
        $rows->orderBy('a.'.ltrim($order, '-'), str_starts_with($order, '-') ? 'desc' : 'asc')->orderBy('a.id');
        return ProjectCollection::page($request, $rows, $render);
    }
}
