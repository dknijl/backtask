<?php

namespace App\WorkItems;

use App\Webhooks\DomainWebhooks;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class IssueLifecycle
{
    public function archived(Request $request, WorkItemController $items): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        abort_unless($access->project->role >= 15, 403);
        $query = WorkItemRead::inProject($access->project->workspace_id, $access->project->id, archived: true);
        if ($issue = $request->route('issue')) {
            $record = $query->where('i.id', $issue)->firstOrFail();
            $resource = WorkItemRead::resource($record, false);
            $resource['description_display_html'] = app(WorkItemDescription::class)->html($record->description_html ?? '');
            return response()->json($resource);
        }
        if ($request->query('show_sub_issues') === 'false') {
            $query->whereNull('i.parent_id');
        }
        return $items->filteredList($request, $access, $query);
    }

    public function removed(Request $request): JsonResponse
    {
        $access = ProjectAccess::resolve($request);
        $query = DB::table('issues')->where('project_id', $access->project->id)->where('workspace_id', $access->project->workspace_id)
            ->where(fn ($rows) => $rows->whereNotNull('archived_at')->orWhereNotNull('deleted_at'));
        if ($access->project->role === 5 && !$access->project->guest_view_all_features) {
            $query->where('created_by_id', $access->actor);
        }
        if ($request->query->has('updated_at__gt')) {
            $value = $request->query('updated_at__gt');
            abort_if(Validator::make(['since' => $value], ['since' => 'required|date'])->fails(), 400);
            $query->where('updated_at', '>', CarbonImmutable::parse($value)->utc());
        }
        return response()->json($query->orderBy('updated_at')->orderBy('id')->pluck('id'));
    }

    public function archive(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request, true);
            abort_unless($access->project->role >= 15, 403);
            $restore = $request->isMethod('DELETE');
            $date = $restore ? null : today()->toDateString();
            $ids = $this->ids($request);
            $rows = WorkItemRead::inProject($access->project->workspace_id, $access->project->id, archived: $restore)
                ->whereIn('i.id', $ids)->get();
            abort_unless($rows->count() === count($ids), 404);
            if (!$restore && $rows->contains(fn ($row) => !in_array($row->state_group, ['completed', 'cancelled'], true))) {
                return response()->json($request->route('issue') ? ['error' => 'Can only archive completed or cancelled state group issue']
                    : ['error_code' => 4091, 'error_message' => 'INVALID_ARCHIVE_STATE_GROUP'], 400);
            }
            foreach ($rows as $row) {
                DB::table('issues')->where('id', $row->id)->update(['archived_at' => $date, 'updated_by_id' => $access->actor, 'updated_at' => now()]);
                $this->activity($access, $row, 'updated', ['field' => 'archived_at', 'old_value' => $row->archived_at, 'new_value' => $date]);
                DomainWebhooks::record($access, 'issue', $row->id, 'updated', ['archived_at' => [$row->archived_at, $date]]);
            }
            return $restore ? response()->noContent() : response()->json(['archived_at' => $date]);
        });
    }

    public function delete(Request $request): JsonResponse|Response
    {
        return DB::transaction(function () use ($request) {
            $access = ProjectAccess::resolve($request, true);
            $single = $request->route('issue');
            if (!$single || $access->external) {
                abort_unless($access->project->role >= ($single ? 15 : 20), 403);
            }
            $ids = $this->ids($request);
            $rows = DB::table('issues')->where('workspace_id', $access->project->workspace_id)->where('project_id', $access->project->id)
                ->whereNull('deleted_at')->whereIn('id', $ids)->get(['id', 'name', 'created_by_id']);
            abort_unless($rows->count() === count($ids), 404);
            foreach ($rows as $row) {
                abort_unless($access->project->role === 20 || $row->created_by_id === $access->actor, 403);
                $this->activity($access, $row, 'deleted', ['old_value' => $row->name]);
                DomainWebhooks::record($access, 'issue', $row->id, 'deleted');
            }
            \App\Backtask\IssueRecovery::remember($access,$ids);
            foreach (['backtask_issue_categories','backtask_issue_versions','backtask_custom_issue_values'] as $table) {
                DB::table($table)->whereIn('issue_id',$ids)->delete();
            }
            $stamp = ['updated_at' => now(), 'deleted_at' => now(), 'updated_by_id' => $access->actor];
            foreach (['cycle_issues', 'module_issues'] as $table) {
                DB::table($table)->where('project_id', $access->project->id)->where('workspace_id', $access->project->workspace_id)
                    ->whereIn('issue_id', $ids)->whereNull('deleted_at')->update($stamp);
            }
            DB::table('user_recent_visits')->where('project_id', $access->project->id)->where('workspace_id', $access->project->workspace_id)
                ->where('entity_name', 'issue')->whereIn('entity_identifier', $ids)->delete();
            DB::table('issues')->where('workspace_id', $access->project->workspace_id)->where('project_id', $access->project->id)->whereIn('id', $ids)->update($stamp);
            return $single ? response()->noContent() : response()->json(['message' => count($ids).' issues were deleted']);
        });
    }

    private function ids(Request $request): array
    {
        if ($id = $request->route('issue')) {
            return [$id];
        }
        $validator = Validator::make($request->all(), ['issue_ids' => 'required|array|list|min:1|max:1000', 'issue_ids.*' => 'required|uuid|distinct']);
        abort_if($validator->fails(), 400, 'Issue IDs are required');
        return $validator->validated()['issue_ids'];
    }

    private function activity(ProjectAccess $access, object $issue, string $verb, array $change): void
    {
        DB::table('issue_activities')->insert($change + ['id' => (string) Str::uuid(), 'workspace_id' => $access->project->workspace_id,
            'project_id' => $access->project->id, 'issue_id' => $issue->id, 'created_by_id' => $access->actor, 'actor_id' => $access->actor,
            'created_at' => now(), 'updated_at' => now(), 'verb' => $verb, 'comment' => '', 'attachments' => '{}', 'epoch' => now()->timestamp]);
    }
}
