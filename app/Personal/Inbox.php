<?php

namespace App\Personal;

use App\WorkItems\ProjectCollection;
use App\Workspaces\ExternalMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final class Inbox
{
    public function __invoke(Request $request): Response
    {
        return DB::transaction(function () use ($request) {
            $scope = WorkspaceData::current($request, !$request->isMethodSafe());
            $rows = $scope->own('notifications','receiver_id')->where(fn ($q) => $q->whereNull('project_id')->orWhereIn('project_id', $scope->projects()->select('p.id')))
                ->where(fn ($q) => $q->where('entity_name','!=','issue')->orWhereIn('entity_identifier',$scope->issues()->select('i.id')));
            $resource = static function ($row) {
                $actor = DB::table('users')->where('id',$row->triggered_by_id)->first();
                $intake = $row->entity_name === 'issue' && DB::table('intake_issues')->where('workspace_id',$row->workspace_id)
                    ->where('project_id',$row->project_id)->where('issue_id',$row->entity_identifier)->whereNull('deleted_at')->exists();
                $notice = WorkspaceData::resource($row, ['data','message'], ['workspace','project','triggered_by','receiver','created_by','updated_by']);
                $activity = $notice['data']->issue_activity ?? null;
                if ($activity && ($activity->field ?? null) === 'comment') {
                    $id = $activity->new_identifier ?? $activity->old_identifier ?? null;
                    $comment = $id && \Illuminate\Support\Str::isUuid($id) ? DB::table('issue_comments')->where('id',$id)->where('issue_id',$row->entity_identifier)
                        ->where('project_id',$row->project_id)->where('workspace_id',$row->workspace_id)->whereNull('deleted_at')->first(['id','comment_stripped']) : null;
                    $activity->comment_id = $comment?->id;
                    $activity->issue_comment = $comment?->comment_stripped ?? '';
                    $activity->old_value = $activity->new_value = null;
                }
                return $notice + [
                    'is_mentioned_notification' => str_contains(strtolower($row->sender),'mentioned'),
                    'triggered_by_details' => $actor ? ExternalMember::user($actor,false) + ['is_bot'=>(bool) $actor->is_bot] : null,
                    'is_inbox_issue'=>$intake, 'is_intake_issue'=>$intake,
                ];
            };
            $kind = $request->route('kind');
            if ($kind === 'unread') {
                $rows->whereNull('read_at')->whereNull('archived_at')->where(fn ($q) => $q->whereNull('snoozed_till')->orWhere('snoozed_till','<=',now()));
                $mentioned = (clone $rows)->whereLike('sender','%mentioned%')->count();
                return response()->json(['total_unread_notifications_count' => $rows->count() - $mentioned, 'mention_unread_notifications_count' => $mentioned]);
            }
            $audit = ['updated_at' => now(), 'updated_by_id' => $scope->actor];
            if ($id = $request->route('record')) {
                $rows->where('id', $id);
                (clone $rows)->firstOrFail();
                if ($kind) {
                    $rows->update([($kind === 'read' ? 'read_at' : 'archived_at') => $request->isMethod('POST') ? now() : null] + $audit);
                } elseif ($request->isMethod('DELETE')) {
                    $rows->update(['deleted_at' => now()] + $audit);
                    return response()->noContent();
                } elseif ($request->isMethod('PATCH')) {
                    $snooze = $request->input('snoozed_till');
                    abort_unless($snooze === null || (is_string($snooze) && strtotime($snooze) !== false), 400);
                    $rows->update(['snoozed_till' => $snooze === null ? null : now()->parse($snooze)->utc()] + $audit);
                }
                return response()->json($resource($rows->firstOrFail()));
            }
            $rows->whereNull('archived_at', 'and', $request->boolean('archived'));
            if ($request->boolean('snoozed')) {
                $rows->where('snoozed_till','>',now());
            } else {
                $rows->where(fn ($q) => $q->whereNull('snoozed_till')->orWhere('snoozed_till','<=',now()));
            }
            if ($request->has('read')) {
                $rows->whereNull('read_at', 'and', $request->boolean('read'));
            }
            $rows->whereLike('sender', '%mentioned%', not: !$request->boolean('mentioned'));
            $types = explode(',', (string) $request->input('type', 'all'));
            if (!in_array('all', $types, true)) {
                $rows->where(function ($q) use ($types, $scope) {
                    $q->whereRaw('1 = 0');
                    foreach (['created' => ['issues','created_by_id','id'], 'assigned' => ['issue_assignees','assignee_id','issue_id'],
                        'watching' => ['issue_subscribers','subscriber_id','issue_id']] as $key => [$table,$actor,$target]) {
                        if (in_array($key, $types, true)) {
                            $q->orWhereIn('entity_identifier', $scope->own($table, $actor)->select($target));
                        }
                    }
                });
            }
            if ($kind === 'mark-all-read') {
                $rows->whereNull('read_at')->update(['read_at' => now()] + $audit);
                return response()->json(['message' => 'Successful']);
            }
            $rows->orderByDesc('created_at')->orderBy('id');
            if ($request->query->has('cursor') && $request->query->has('per_page')) {
                return ProjectCollection::page($request, $rows, $resource);
            }
            return response()->json($rows->get()->map($resource));
        }, 3);
    }
}
