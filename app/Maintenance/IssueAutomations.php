<?php

namespace App\Maintenance;

use App\Personal\ActivityInbox;
use App\WorkItems\IssueSnapshots;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IssueAutomations
{
    public function wakeIntakes(): int
    {
        $due = DB::table('intake_issues')->whereNull('deleted_at')->where('status', 0);
        $now = now('UTC');
        // Imported SQLite values can include offsets or an ISO 'T' separator.
        if (DB::getDriverName() === 'sqlite') {
            $due->whereRaw('julianday(snoozed_till) <= julianday(?)', [$now->toIso8601String()]);
        } else {
            $due->where('snoozed_till', '<=', $now);
        }
        return $due->update(['status' => -2, 'snoozed_till' => null, 'updated_at' => $now]);
    }

    public function updateInactiveIssues(): int
    {
        $now = now('UTC');
        $count = 0;
        $projects = $this->projects()->select('p.id')->lazyById(100, 'p.id', 'id');
        foreach ($projects as $candidate) {
            // Archive first so a work item closed by this occurrence stays visible to the team.
            foreach (['archive_in', 'close_in'] as $policy) {
                $after = null;
                do {
                    [$after, $changed] = DB::transaction(fn () =>
                        $this->applyBatch($candidate->id, $policy, $after, $now), 3);
                    $count += $changed;
                } while ($after !== null);
            }
        }
        return $count;
    }

    private function projects(): Builder
    {
        return DB::table('projects as p')->join('workspaces as w', 'w.id', '=', 'p.workspace_id')
            ->whereNull('w.deleted_at')->whereNull('p.deleted_at')->whereNull('p.archived_at')
            ->where(fn ($query) => $query->where('p.archive_in','>',0)->orWhere('p.close_in','>',0));
    }

    private function applyBatch(string $id, string $policy, ?string $after, Carbon $now): array
    {
        // Member writes and policy edits acquire this project lock before changing its issue rows.
        $project = $this->projects()->where('p.id', $id)->where('p.'.$policy, '>', 0)
            ->lockForUpdate()->first(['p.*', 'w.owner_id as workspace_owner']);
        if (!$project) return [null, 0];

        $scope = ['workspace_id' => $project->workspace_id, 'project_id' => $project->id];
        $archive = $policy === 'archive_in';
        $target = null;
        if (!$archive) {
            $target = DB::table('states')->where($scope)->whereNull('deleted_at')->where('is_triage', false)
                ->when($project->default_state_id, fn ($q, $id) => $q->where('id', $id),
                    fn ($q) => $q->where('group', 'cancelled'))
                ->orderBy('sequence')->orderBy('id')->first();
            if (!$target) return [null, 0];
        }

        $rows = DB::table('issues as i')->join('states as s', function ($join) {
            $join->on('s.id', '=', 'i.state_id')->on('s.project_id', '=', 'i.project_id')->on('s.workspace_id', '=', 'i.workspace_id');
        })->where('i.project_id', $project->id)->where('i.workspace_id', $project->workspace_id)
            ->whereNull('i.deleted_at')->whereNull('i.archived_at')->where('i.is_draft', false)->whereNull('s.deleted_at')
            ->whereIn('s.group', $archive ? ['completed','cancelled'] : ['backlog','unstarted','started'])
            ->where('i.updated_at', '<=', $now->copy()->subDays(30 * $project->$policy))
            ->when($target, fn ($q) => $q->where('i.state_id', '!=', $target->id))
            ->when($after, fn ($q) => $q->where('i.id', '>', $after))
            ->whereNotExists(function ($q) {
                $q->from('intake_issues as n')->whereColumn('n.issue_id','i.id')->whereColumn('n.project_id','i.project_id')
                    ->whereColumn('n.workspace_id','i.workspace_id')->whereNull('n.deleted_at')->whereIn('n.status', [-2, 0]);
            });

        foreach (['cycle' => 'end_date', 'module' => 'target_date'] as $group => $end) {
            // Any live cycle or module without an elapsed end date keeps the issue active.
            $rows->whereNotExists(function ($q) use ($group, $end, $now) {
                $q->from($group.'_issues as link')->join($group.'s as g', 'g.id', '=', 'link.'.$group.'_id')
                    ->whereColumn('link.issue_id', 'i.id')->whereColumn('link.workspace_id', 'i.workspace_id')
                    ->whereColumn('link.project_id', 'i.project_id')->whereColumn('g.project_id', 'i.project_id')
                    ->whereColumn('g.workspace_id', 'i.workspace_id')->whereNull('link.deleted_at')->whereNull('g.deleted_at')
                    ->where(fn ($q) => $q->whereNull('g.'.$end)->orWhere('g.'.$end, '>=', $group === 'module' ? $now->toDateString() : $now));
            });
        }
        $batch = $rows->orderBy('i.id')->limit(100)->get(['i.id', 's.id as old_state', 's.name as old_state_name']);
        $actor = $project->created_by_id ?? $project->workspace_owner;
        foreach ($batch as $issue) {
            $changes = $archive ? ['archived_at' => $now->toDateString()] : [
                'state_id' => $target->id, 'completed_at' => $target->group === 'completed' ? $now : null,
            ];
            DB::table('issues')->where($scope)->where('id', $issue->id)
                ->update($changes + ['updated_at' => $now, 'updated_by_id' => $actor]);
            $activity = $archive ? ['field' => 'archived_at', 'comment' => 'Backtask has archived the issue', 'new_value' => 'archive'] :
                ['field' => 'state', 'comment' => 'Backtask updated the state to ', 'old_value' => $issue->old_state_name,
                    'old_identifier' => $issue->old_state, 'new_value' => $target->name, 'new_identifier' => $target->id];
            ActivityInbox::record($activity + $scope + ['id' => (string) Str::uuid(), 'issue_id' => $issue->id,
                'created_at' => $now, 'updated_at' => $now, 'actor_id' => $actor, 'verb' => 'updated',
                'epoch' => $now->timestamp, 'attachments' => '{}'], subscribeActor: false);
            IssueSnapshots::recordForProject($project->workspace_id, $project->id, $actor, $issue->id);
        }
        return [$batch->count() === 100 ? $batch->last()->id : null, $batch->count()];
    }
}
